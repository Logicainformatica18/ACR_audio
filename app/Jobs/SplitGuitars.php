<?php

namespace App\Jobs;

use App\Models\Song;
use App\Models\Track;
use App\Services\DeviceInfo;
use App\Services\GpuMemory;
use App\Services\GuitarSplitter;
use App\Services\QueueWatchdog;
use App\Services\Separator;
use App\Services\Waveform;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Throwable;

/**
 * Divide la pista de guitarra de una canción ya separada en "Guitarra solista"
 * (guitar_lead) y "Guitarra rítmica" (guitar_rhythm).
 *
 * - Va en la cola "separation" y comparte el candado de audio-separator: nunca
 *   usa la GPU a la vez que una separación.
 * - Solo reemplaza la pista "guitar": las demás pistas y sus ajustes del
 *   mezclador (volumen, silencios...) no se tocan.
 * - Si falla, la canción sigue como estaba (con la guitarra entera).
 */
class SplitGuitars implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 0;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $timeout;

    public function __construct(public Song $song)
    {
        $this->onQueue(SeparateSong::QUEUE);
        $this->timeout = config('audio.guitars.timeout') + 120;
    }

    /** Pone en cola la división con la opción indicada (becruily, htdemucs o paneo). */
    public static function enqueue(Song $song, string $mode): void
    {
        QueueWatchdog::forgetJobs(self::class, $song->id);
        Cache::forget(self::progressKey($song->id));
        $song->update(['guitar_split' => $mode, 'guitar_status' => Song::STATUS_PENDING, 'guitar_error' => null]);
        self::dispatch($song);
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('audio-separator'))
                ->shared()
                ->releaseAfter(15)
                ->expireAfter(config('audio.guitars.timeout') + 300),
        ];
    }

    public static function progressKey(int $songId): string
    {
        return "guitar-progress:{$songId}";
    }

    /** Último latido del proceso: si se para (worker cerrado), se puede volver a pedir. */
    public static function beatKey(int $songId): string
    {
        return "guitar-beat:{$songId}";
    }

    public function handle(GuitarSplitter $splitter): void
    {
        $song = $this->song->fresh();
        if (! $song || $song->guitar_status !== Song::STATUS_PENDING) {
            return; // borrada, cancelada o ya hecha
        }
        $mode = GuitarSplitter::isMode($song->guitar_split) ? $song->guitar_split : 'becruily';

        $disk = Storage::disk('audio');
        $guitar = $song->tracks()->where('stem', 'guitar')->first();
        if (! $song->isSeparated() || ! $guitar) {
            $this->markFailed($song, 'La canción no tiene una pista de guitarra entera para dividir.');

            return;
        }
        if ($problem = $splitter->problem()) {
            $this->markFailed($song, $problem);

            return;
        }
        $input = $disk->path($song->originalPath());
        if (! is_file($input) || ! $disk->exists($guitar->path())) {
            $this->markFailed($song, 'No se encuentra el audio de la canción.');

            return;
        }

        $started = Song::whereKey($song->id)->where('guitar_status', Song::STATUS_PENDING)
            ->update(['guitar_status' => Song::STATUS_PROCESSING, 'guitar_error' => null]);
        if ($started === 0) {
            return;
        }

        $work = $song->directory().'/guitarras';
        QueueWatchdog::deleteDirectory($work);
        $disk->makeDirectory($work);

        $timeout = (int) config('audio.guitars.timeout');
        $stallAfter = (int) config('audio.guitars.stall_timeout', 300);
        $log = '';
        $shown = 0;
        Cache::put(self::progressKey($song->id), 0, now()->addHours(2));
        Cache::put(self::beatKey($song->id), now()->timestamp, now()->addHours(2));

        // Un segundo intento solo si el primero se quedó sin memoria (GpuMemory).
        for ($attempt = 1; ; $attempt++) {
            $process = $splitter->process($input, $disk->path($work), $mode, $disk->path($guitar->path()), $timeout);
            $from = strlen($log);
            $lastActivity = microtime(true);
            $lastCheck = 0.0;

            try {
                $process->start();
                Song::whereKey($song->id)->update(['guitar_pid' => $process->getPid()]);

                while ($process->isRunning()) {
                    $out = $process->getIncrementalOutput().$process->getIncrementalErrorOutput();
                    $now = microtime(true);
                    if ($out !== '') {
                        $log .= $out;
                        $lastActivity = $now;
                        if (strlen($log) > 200_000) {
                            $log = substr($log, -150_000);
                        }
                    }
                    if ($now - $lastCheck >= 1) {
                        $lastCheck = $now;
                        $percent = Separator::progressFromOutput(substr($log, -4000));
                        if ($percent !== null && $percent > $shown) {
                            $shown = $percent;
                            Cache::put(self::progressKey($song->id), $shown, now()->addHours(2));
                        }
                        Cache::put(self::beatKey($song->id), now()->timestamp, now()->addHours(2));
                        if (Song::whereKey($song->id)->value('guitar_status') !== Song::STATUS_PROCESSING) {
                            $process->stop(3); // cancelada o canción borrada
                            $this->cleanUp($song, $work);

                            return;
                        }
                    }
                    if ($now - $lastActivity > $stallAfter) {
                        $process->stop(3);
                        $this->cleanUp($song, $work);
                        $this->markFailed($song, "Se colgó: no avanzó en {$stallAfter} s (se quedó en {$shown} %). Pulsa Reintentar.", $log);

                        return;
                    }
                    $process->checkTimeout();
                    usleep(250_000);
                }
                $log .= $process->getIncrementalOutput().$process->getIncrementalErrorOutput();
            } catch (ProcessTimedOutException) {
                $this->cleanUp($song, $work);
                $this->markFailed($song, 'Superó el tiempo máximo ('.round($timeout / 60).' min). Puedes subir GUITARS_TIMEOUT en el .env.', $log);

                return;
            }

            if (Song::whereKey($song->id)->value('guitar_status') !== Song::STATUS_PROCESSING) {
                $this->cleanUp($song, $work); // cancelada justo al terminar

                return;
            }
            if ($process->isSuccessful()) {
                break;
            }

            $outOfMemory = GpuMemory::isOutOfMemory(substr($log, min($from, strlen($log))));
            if ($outOfMemory && $attempt === 1) {
                $log .= "\n".GpuMemory::RETRY_NOTE."\n";
                QueueWatchdog::deleteDirectory($work);
                Cache::put(self::beatKey($song->id), now()->timestamp, now()->addHours(2));
                GpuMemory::release();
                if (Song::whereKey($song->id)->value('guitar_status') !== Song::STATUS_PROCESSING) {
                    $this->cleanUp($song, $work); // cancelada mientras esperaba

                    return;
                }
                $disk->makeDirectory($work);

                continue;
            }
            $this->cleanUp($song, $work);
            $this->markFailed($song, $outOfMemory ? GpuMemory::MESSAGE : SeparateSong::errorSummary($log, $process->getExitCode()), $log);

            return;
        }

        $files = [];
        foreach (GuitarSplitter::STEMS as $stem) {
            foreach (['flac', 'wav'] as $ext) {
                if ($disk->exists("{$work}/{$stem}.{$ext}")) {
                    $files[$stem] = "{$work}/{$stem}.{$ext}";
                    break;
                }
            }
        }
        if (count($files) !== count(GuitarSplitter::STEMS)) {
            $this->cleanUp($song, $work);
            $this->markFailed($song, 'Terminó sin generar las dos pistas de guitarra.', $log);

            return;
        }

        // Pistas finales en FLAC de 16 bits (guitarras.py escribió WAV de 24 bits).
        Cache::put(self::beatKey($song->id), now()->timestamp, now()->addHours(2));
        $files = SeparateSong::encodeStems($song, $work, $files, $log);

        $created = DB::transaction(function () use ($song, $disk, $files, $guitar) {
            $order = array_keys(config('audio.stems'));
            $created = [];
            foreach ($files as $stem => $file) {
                $fileName = $stem.'.'.strtolower(pathinfo($file, PATHINFO_EXTENSION)); // nombre fijo del servidor
                $target = $song->stemsDirectory().'/'.$fileName;
                $song->tracks()->where('stem', $stem)->delete();
                $disk->delete($target);
                $disk->move($file, $target);
                $created[] = $song->tracks()->create([
                    'stem' => $stem,
                    'file_name' => $fileName,
                    'size' => $disk->size($target),
                    'position' => (int) array_search($stem, $order),
                ]);
            }
            // La guitarra entera se reemplaza (sus ajustes del mezclador se van con ella).
            $disk->delete($guitar->path());
            $guitar->delete();

            // Posiciones según el orden de config/audio.php (el original no se mueve).
            foreach ($song->tracks()->where('stem', '!=', Track::ORIGINAL)->get() as $track) {
                $position = array_search($track->stem, $order, true);
                if ($position !== false && $track->position !== $position) {
                    $track->update(['position' => $position]);
                }
            }

            return $created;
        });
        $this->cleanUp($song, $work);

        foreach ($created as $track) {
            $track->update(['peaks' => Waveform::compute($disk->path($track->path()))]);
        }

        Song::whereKey($song->id)->where('guitar_status', Song::STATUS_PROCESSING)->update([
            'guitar_status' => Song::STATUS_READY,
            'guitar_error' => null,
            'log' => self::appendLog($song, "Guitarra solista / rítmica ({$mode})", $log),
        ]);
    }

    public function failed(?Throwable $e): void
    {
        $song = $this->song->fresh();
        if ($song && $song->guitarsBusy()) {
            $this->markFailed($song, 'Error inesperado: '.Str::limit($e?->getMessage() ?? 'desconocido', 400));
        }
    }

    /** Añade la salida de este paso al log de la canción (se ve en «Ver detalles»). */
    private static function appendLog(Song $song, string $title, string $log): string
    {
        $device = DeviceInfo::fromGuitarOutput($log);
        // El log actual, no el de cuando empezó: los acordes pudieron añadir su parte mientras tanto.
        $current = Song::whereKey($song->id)->value('log') ?? '';

        return trim($current."\n\n=== {$title} ===\n".($device ? $device."\n" : '').SeparateSong::cleanLog(mb_substr($log, -100_000)));
    }

    private function cleanUp(Song $song, string $work): void
    {
        QueueWatchdog::deleteDirectory($work);
        Song::whereKey($song->id)->update(['guitar_pid' => null]);
        Cache::forget(self::progressKey($song->id));
        Cache::forget(self::beatKey($song->id));
    }

    private function markFailed(Song $song, string $error, string $log = ''): void
    {
        $update = ['guitar_status' => Song::STATUS_FAILED, 'guitar_error' => Str::limit($error, 490), 'guitar_pid' => null];
        if ($log !== '') {
            $update['log'] = self::appendLog($song, 'Guitarra solista / rítmica (error)', $log);
        }
        Song::whereKey($song->id)->update($update);
        Cache::forget(self::progressKey($song->id));
        Cache::forget(self::beatKey($song->id));
    }
}
