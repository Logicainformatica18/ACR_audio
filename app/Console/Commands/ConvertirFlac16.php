<?php

namespace App\Console\Commands;

use App\Models\Song;
use App\Models\Track;
use App\Services\StemEncoder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Convierte las pistas separadas que aún no están en FLAC de 16 bits (las de
 * antes de la fase A: FLAC de 24 bits o WAV). Los originales NO se tocan.
 *
 *   php artisan audio:flac16 --simular   cuántas y cuánto se ganaría, sin cambiar nada
 *   php artisan audio:flac16             convierte
 *
 * Cada archivo se codifica aparte y se comprueba (16 bits, misma duración)
 * antes de reemplazar al anterior; si algo falla, esa pista se queda como estaba.
 * Se saltan las canciones con una separación o división de guitarra en marcha.
 */
class ConvertirFlac16 extends Command
{
    protected $signature = 'audio:flac16 {--simular : Solo cuenta lo que haría, sin cambiar nada}';

    protected $description = 'Convierte las pistas separadas a FLAC de 16 bits (los originales no se tocan)';

    public function handle(): int
    {
        $disk = Storage::disk('audio');
        $simulate = (bool) $this->option('simular');
        $count = 0;
        $before = 0;
        $after = 0;
        $failed = 0;
        $skipped = 0;

        $tracks = Track::with('song')->where('stem', '!=', Track::ORIGINAL)->orderBy('song_id')->orderBy('position')->get();
        foreach ($tracks as $track) {
            $song = $track->song;
            if (! $song) {
                continue;
            }
            if ($song->isSeparating() || in_array($song->guitar_status, [Song::STATUS_PENDING, Song::STATUS_PROCESSING], true)) {
                $skipped++;

                continue;
            }
            $path = $track->path();
            if (! $disk->exists($path)) {
                continue;
            }
            $file = $disk->path($path);
            if (StemEncoder::isFlac16($file)) {
                continue;
            }

            $size = (int) $disk->size($path);
            $label = "«{$song->title}» (#{$song->id}) {$track->label()}";
            if ($simulate) {
                $count++;
                $before += $size;
                $this->line("  {$label}: ".self::mb($size));

                continue;
            }

            // Mismo nombre si ya era .flac; un .wav pasa a .flac.
            $newName = pathinfo($track->file_name, PATHINFO_FILENAME).'.flac';
            $newPath = $song->stemsDirectory().'/'.$newName;
            $problem = StemEncoder::toFlac16($file, $disk->path($newPath));
            if ($problem !== null) {
                $failed++;
                $this->warn("  {$label}: no se convirtió ({$problem})");

                continue;
            }
            if ($newPath !== $path) {
                $disk->delete($path);
            }
            $newSize = (int) $disk->size($newPath);
            $track->update(['file_name' => $newName, 'size' => $newSize]);
            $count++;
            $before += $size;
            $after += $newSize;
            $this->line("  {$label}: ".self::mb($size).' → '.self::mb($newSize));
        }

        if ($count === 0) {
            $this->info($failed ? "No se convirtió ninguna pista ({$failed} con error)." : 'Todas las pistas ya están en FLAC de 16 bits.');
        } elseif ($simulate) {
            $this->info("Se convertirían {$count} pistas (".self::mb($before).' ahora). Ejecuta sin --simular para hacerlo.');
        } else {
            $this->info("Convertidas {$count} pistas: ".self::mb($before).' → '.self::mb($after)
                .' (se recuperaron '.self::mb($before - $after).').');
        }
        if ($skipped) {
            $this->warn("Se saltaron {$skipped} pistas de canciones que se están procesando: vuelve a ejecutarlo cuando terminen.");
        }
        if ($failed && $count) {
            $this->warn("{$failed} pistas no se pudieron convertir y quedan como estaban.");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private static function mb(int $bytes): string
    {
        return number_format($bytes / 1048576, 1, ',', '.').' MB';
    }
}
