<?php

namespace App\Jobs;

use App\Models\Song;
use App\Services\YoutubeEngine;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Throwable;

/**
 * Descarga el video de YouTube SIN audio (H.264/mp4 de hasta
 * YOUTUBE_VIDEO_QUALITY px de alto) en la carpeta de la canción, para verlo
 * sincronizado en el mezclador. Va en la cola "descargas", por turno con las
 * descargas de audio y con la misma espera entre descargas (YOUTUBE_DELAY).
 * Si falla, la canción no cambia: solo queda sin video (y se puede reintentar).
 */
class DownloadYoutubeVideo implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 0;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $timeout;

    public function __construct(public Song $song)
    {
        $this->onQueue(DownloadYoutube::QUEUE);
        $this->timeout = config('audio.youtube.timeout') + 60;
    }

    /** Pone la descarga del video en la cola (si está activado y la canción es de YouTube). */
    public static function enqueue(Song $song): bool
    {
        if (! config('audio.youtube.video') || ! preg_match(YoutubeEngine::VIDEO_ID, (string) $song->youtube_id)) {
            return false;
        }
        $marked = Song::whereKey($song->id)
            ->where(fn ($q) => $q->whereNull('video_status')->orWhereIn('video_status', [Song::STATUS_FAILED, Song::STATUS_CANCELED]))
            ->update(['video_status' => Song::STATUS_PENDING, 'video_error' => null]);
        if ($marked) {
            self::dispatch($song->fresh());
        }

        return (bool) $marked;
    }

    /** Alto máximo permitido (YOUTUBE_VIDEO_QUALITY, a uno de los valores habituales). */
    public static function height(): int
    {
        $q = (int) config('audio.youtube.video_quality', 720);
        foreach ([360, 480, 720, 1080] as $h) {
            if ($q <= $h) {
                return $h;
            }
        }

        return 1080;
    }

    public function middleware(): array
    {
        // El mismo turno que las descargas de audio: una cosa a la vez contra YouTube.
        return [(new WithoutOverlapping(DownloadYoutube::LOCK))->shared()->releaseAfter(5)->expireAfter(config('audio.youtube.timeout') + 120)];
    }

    public function handle(YoutubeEngine $engine): void
    {
        $song = $this->song->fresh();
        if (! $song || $song->video_status !== Song::STATUS_PENDING || ! preg_match(YoutubeEngine::VIDEO_ID, (string) $song->youtube_id)) {
            return;
        }
        if ($problem = $engine->problem()) {
            $this->markFailed($song, $problem);

            return;
        }
        if (! DownloadYoutube::waitForTurn(fn () => Song::whereKey($song->id)->where('video_status', Song::STATUS_PENDING)->exists())) {
            return;
        }
        if (Song::whereKey($song->id)->where('video_status', Song::STATUS_PENDING)->update(['video_status' => Song::STATUS_PROCESSING]) === 0) {
            return;
        }

        $disk = Storage::disk('audio');
        $dir = $song->directory();
        $disk->makeDirectory($dir);
        $absDir = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $disk->path($dir));

        $process = $engine->process(['video', $song->youtube_id, $absDir, (string) self::height()], (int) config('audio.youtube.timeout'));
        // Sin salida nueva en este tiempo: se da por colgada.
        $process->setIdleTimeout((int) config('audio.youtube.stall_timeout', 180));
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            $this->cleanPartial($dir);
            $this->markFailed($song, 'La descarga del video se colgó o tardó demasiado. Pulsa Reintentar.');

            return;
        } finally {
            Cache::put(DownloadYoutube::LAST_DOWNLOAD_KEY, microtime(true), 3600);
        }

        $result = null;
        $error = null;
        foreach (preg_split('/\r?\n/', $process->getOutput()) as $line) {
            $event = json_decode(trim($line), true);
            if (is_array($event) && ($event['tipo'] ?? null) === 'fin') {
                $result = $event;
            } elseif (is_array($event) && ($event['tipo'] ?? null) === 'error') {
                $error = (string) ($event['mensaje'] ?? '');
            }
        }
        $file = (string) ($result['archivo'] ?? '');
        if (! $process->isSuccessful() || ! preg_match('/^video\.(mp4|webm)$/', $file) || ! $disk->exists("{$dir}/{$file}")) {
            $this->cleanPartial($dir);
            $this->markFailed($song, $error ?: 'yt-dlp terminó sin descargar el video.');

            return;
        }
        // Si antes había otro formato (video.webm), se borra.
        foreach ($disk->files($dir) as $other) {
            if (preg_match('/^video\.(mp4|webm)$/', basename($other)) && basename($other) !== $file) {
                $disk->delete($other);
            }
        }

        Song::whereKey($song->id)->where('video_status', Song::STATUS_PROCESSING)->update([
            'video_status' => Song::STATUS_READY,
            'video_file' => $file,
            'video_size' => $disk->size("{$dir}/{$file}"),
            'video_height' => isset($result['alto']) ? (int) $result['alto'] : null,
            'video_error' => null,
        ]);
    }

    /** Borra lo que quedó a medias (video.mp4.part, etc.); nunca el audio. */
    private function cleanPartial(string $dir): void
    {
        $disk = Storage::disk('audio');
        foreach ($disk->files($dir) as $file) {
            $name = basename($file);
            if (str_starts_with($name, 'video.') && ! preg_match('/^video\.(mp4|webm)$/', $name)) {
                $disk->delete($file);
            }
        }
    }

    public function failed(?Throwable $e): void
    {
        $song = $this->song->fresh();
        if ($song && in_array($song->video_status, [Song::STATUS_PENDING, Song::STATUS_PROCESSING], true)) {
            $this->markFailed($song, 'Error inesperado: '.Str::limit($e?->getMessage() ?? 'desconocido', 400));
        }
    }

    private function markFailed(Song $song, string $error): void
    {
        Song::whereKey($song->id)->update(['video_status' => Song::STATUS_FAILED, 'video_error' => Str::limit($error, 490)]);
    }
}
