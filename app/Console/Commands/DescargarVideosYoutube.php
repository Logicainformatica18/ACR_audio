<?php

namespace App\Console\Commands;

use App\Http\Controllers\MixerController;
use App\Jobs\DownloadYoutubeVideo;
use App\Models\Song;
use App\Services\YoutubeEngine;
use Illuminate\Console\Command;

/**
 * Video de YouTube (solo imagen) para las canciones ya importadas que aún no lo tienen.
 *
 *   php artisan youtube:videos --simular   cuánto ocuparía (pregunta el tamaño a YouTube, sin descargar)
 *   php artisan youtube:videos             los pone en la cola "descargas"
 *
 * Las descargas las hace el worker de descargas, una a una y con YOUTUBE_DELAY
 * segundos entre ellas (igual que las de audio).
 */
class DescargarVideosYoutube extends Command
{
    protected $signature = 'youtube:videos {--simular : Solo calcula cuánto ocuparían, sin descargar nada}';

    protected $description = 'Descarga el video (sin audio) de las canciones de YouTube que no lo tienen';

    public function handle(YoutubeEngine $engine): int
    {
        if (! config('audio.youtube.video')) {
            $this->warn('La descarga de videos está desactivada (YOUTUBE_VIDEO=off en el .env).');

            return self::FAILURE;
        }

        $songs = Song::whereNotNull('youtube_id')->orderBy('id')->get()
            ->filter(fn (Song $s) => $s->hasAudio() && ! in_array($s->video_status, [Song::STATUS_PENDING, Song::STATUS_PROCESSING], true)
                && (MixerController::videoPayload($s)['status'] ?? null) !== Song::STATUS_READY);
        $height = DownloadYoutubeVideo::height();

        if ($songs->isEmpty()) {
            $this->info('Todas tus canciones de YouTube ya tienen su video (o lo están descargando).');

            return self::SUCCESS;
        }

        if (! $this->option('simular')) {
            $n = $songs->filter(fn (Song $s) => DownloadYoutubeVideo::enqueue($s))->count();
            $delay = (int) config('audio.youtube.delay');
            $this->info("{$n} videos en la cola de descargas (hasta {$height}p, {$delay} s entre descargas).");
            $this->line('Los descarga el worker de descargas (iniciar.bat); el avance se ve en el mezclador de cada canción.');

            return self::SUCCESS;
        }

        if ($problem = $engine->problem()) {
            $this->error($problem);

            return self::FAILURE;
        }
        $this->line("Consultando en YouTube el tamaño de {$songs->count()} videos (hasta {$height}p, sin descargar)…");
        $total = 0;
        $unknown = 0;
        $minutes = 0.0;
        foreach ($songs->values() as $i => $song) {
            if ($i > 0) {
                sleep(1); // una consulta por segundo, para no molestar a YouTube
            }
            $info = $engine->run(['tamano', $song->youtube_id, (string) $height], 90);
            $label = "«{$song->title}» (#{$song->id})";
            if (($info['tipo'] ?? '') !== 'tamano') {
                $unknown++;
                $this->warn("  {$label}: no se pudo consultar (".($info['mensaje'] ?? 'error').')');

                continue;
            }
            $minutes += (float) ($info['duracion'] ?? $song->duration ?? 0) / 60;
            if (empty($info['bytes'])) {
                $unknown++;
                $this->line("  {$label}: tamaño desconocido");

                continue;
            }
            $total += (int) $info['bytes'];
            $this->line("  {$label}: ".self::mb((int) $info['bytes']).' · '.($info['alto'] ?? '?').'p · '.($info['vcodec'] ?? '?'));
        }
        $known = $songs->count() - $unknown;
        $this->info('Total: '.self::mb($total)." para {$known} videos (".number_format($minutes, 1, ',', '.').' min)'
            .($unknown ? "; {$unknown} sin tamaño conocido" : '').'. Ejecuta sin --simular para descargarlos.');

        return self::SUCCESS;
    }

    private static function mb(int $bytes): string
    {
        return number_format($bytes / 1048576, 1, ',', '.').' MB';
    }
}
