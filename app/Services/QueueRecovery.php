<?php

namespace App\Services;

use App\Jobs\AnalyzeChords;
use App\Jobs\DownloadYoutube;
use App\Jobs\DownloadYoutubeVideo;
use App\Jobs\SeparateSong;
use App\Jobs\SplitGuitars;
use App\Models\Song;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Al arrancar los workers (iniciar.bat ejecuta «php artisan audio:recuperar»
 * antes de cada uno), busca canciones que quedaron a medias porque se
 * cerraron las ventanas o se apagó el equipo, y reanuda los pasos que faltan:
 *
 * - separación, división de la guitarra, acordes o descarga que estaban en
 *   marcha sin latido (worker muerto) o que el vigilante marcó como
 *   «se interrumpió» hace poco: se vuelven a poner en cola;
 * - pasos «en cola» cuyo trabajo ya no está en la cola (o lo reservó un
 *   worker que murió): se vuelven a encolar;
 * - guitarra pedida que nunca llegó a encolarse y acordes que esperaban a
 *   una separación que ya terminó.
 *
 * Cada paso interrumpido se reanuda UNA vez (en REMEMBER_HOURS): si vuelve a
 * interrumpirse, se queda con un error claro y el botón Reintentar. Los
 * trabajos que siguen latiendo no se tocan.
 */
class QueueRecovery
{
    /** Solo se reanudan pasos interrumpidos hace menos de esto. */
    public const RECENT_HOURS = 24;

    /** Durante cuánto tiempo se recuerda que un paso ya se reanudó una vez. */
    public const REMEMBER_HOURS = 6;

    public const RESUMED_NOTE = '[Recuperación] Se interrumpió (¿se cerraron las ventanas de iniciar.bat?) y se volvió a poner en cola automáticamente.';

    public const SEPARATION_GAVE_UP = 'La separación se interrumpió dos veces seguidas y no se reanudará sola. Pulsa Reintentar.';

    public const GUITAR_GAVE_UP = 'La división de la guitarra se interrumpió dos veces seguidas y no se reanudará sola. Pulsa Reintentar.';

    public const CHORDS_GAVE_UP = 'El análisis de acordes se interrumpió dos veces seguidas. Pulsa «Volver a analizar».';

    public const DOWNLOAD_GAVE_UP = 'La descarga se interrumpió dos veces seguidas. Pulsa Reintentar.';

    /** @var list<string> */
    private array $report = [];

    /** Pasos ya encolados en esta revisión ("paso:id"): no se encolan dos veces. */
    private array $queued = [];

    /**
     * @return list<string> lo que se hizo, en español (vacío si no había nada)
     */
    public static function run(): array
    {
        $lock = Cache::lock('queue-recovery', 120);
        if (! $lock->get()) {
            return []; // otro worker lo está haciendo ahora mismo
        }
        try {
            $self = new self;
            $self->separations();
            $self->guitars();
            $self->chords();
            $self->downloads();
            $self->videos();

            foreach ($self->report as $line) {
                Log::info("Recuperación: {$line}");
            }

            return $self->report;
        } finally {
            $lock->release();
        }
    }

    // ----- Separación -----

    private function separations(): void
    {
        $stale = now()->subSeconds(QueueWatchdog::STALE_AFTER);

        // En marcha sin latido: el worker murió.
        $dead = Song::where('status', Song::STATUS_PROCESSING)
            ->where(fn ($q) => $q->where('heartbeat_at', '<', $stale)
                ->orWhere(fn ($q) => $q->whereNull('heartbeat_at')->where('started_at', '<', $stale)))
            ->get();
        foreach ($dead as $song) {
            if ($this->firstTime('separation', $song)) {
                $this->resumeSeparation($song, 'estaba separándose');
            } else {
                QueueWatchdog::abortSeparation($song, Song::STATUS_FAILED, self::SEPARATION_GAVE_UP);
                $this->report[] = "«{$song->title}» (#{$song->id}): la separación se interrumpió otra vez; queda con error y Reintentar.";
            }
        }

        // Marcadas por el vigilante mientras los workers estaban cerrados.
        $interrupted = Song::where('status', Song::STATUS_FAILED)
            ->where('error', QueueWatchdog::SEPARATION_INTERRUPTED)
            ->where('finished_at', '>=', now()->subHours(self::RECENT_HOURS))
            ->get();
        foreach ($interrupted as $song) {
            if ($this->firstTime('separation', $song)) {
                $this->resumeSeparation($song, 'se había interrumpido');
            }
        }

        // «En cola» sin trabajo en la cola.
        foreach (Song::where('status', Song::STATUS_PENDING)->get() as $song) {
            if (! isset($this->queued["separation:{$song->id}"]) && ! QueueWatchdog::hasLiveJob(SeparateSong::class, $song->id)) {
                QueueWatchdog::forgetJobs(SeparateSong::class, $song->id);
                SeparateSong::dispatch($song);
                $this->report[] = "«{$song->title}» (#{$song->id}): estaba en cola sin trabajo; se volvió a encolar la separación.";
            }
        }
    }

    private function resumeSeparation(Song $song, string $why): void
    {
        if (! $song->hasAudio() || ! Storage::disk('audio')->exists($song->originalPath())) {
            QueueWatchdog::abortSeparation($song, Song::STATUS_FAILED, 'No se encuentra el archivo original de la canción: no se puede reanudar la separación. Vuelve a subirla.');
            $this->report[] = "«{$song->title}» (#{$song->id}): no se puede reanudar (falta el original).";

            return;
        }

        if ($song->process_pid) {
            QueueWatchdog::killTree($song->process_pid, QueueWatchdog::pathNeedle($song));
        }
        QueueWatchdog::deleteDirectory($song->directory().'/work');
        QueueWatchdog::forgetJobs(SeparateSong::class, $song->id);
        Cache::forget(SeparateSong::progressKey($song->id));

        Song::whereKey($song->id)->update([
            'status' => Song::STATUS_PENDING,
            'error' => null,
            'log' => self::RESUMED_NOTE,
            'queued_at' => now(),
            'started_at' => null,
            'finished_at' => null,
            'process_pid' => null,
            'heartbeat_at' => null,
        ]);
        if (! QueueWatchdog::gpuJobAlive()) {
            QueueWatchdog::releaseLock(QueueWatchdog::SEPARATION_LOCK);
        }
        SeparateSong::dispatch($song->fresh());
        $this->queued["separation:{$song->id}"] = true;
        $this->report[] = "«{$song->title}» (#{$song->id}): {$why}; se reanuda la separación.";
    }

    // ----- Guitarra solista / rítmica -----

    private function guitars(): void
    {
        $songs = Song::where(fn ($q) => $q->whereIn('guitar_status', [Song::STATUS_PENDING, Song::STATUS_PROCESSING])
            ->orWhere(fn ($q) => $q->where('guitar_status', Song::STATUS_FAILED)->where('guitar_error', QueueWatchdog::GUITAR_INTERRUPTED))
            // Separada con la división pedida, pero nunca se encoló (el worker se cerró justo al terminar).
            ->orWhere(fn ($q) => $q->whereNull('guitar_status')->whereNotNull('guitar_split')->where('status', Song::STATUS_READY))
        )->where('updated_at', '>=', now()->subHours(self::RECENT_HOURS))->get();

        foreach ($songs as $song) {
            $mode = $song->guitar_split;
            if (! GuitarSplitter::isMode($mode)) {
                continue;
            }
            $hasGuitar = $song->tracks()->where('stem', 'guitar')->exists();

            if ($song->guitar_status === null) {
                if ($song->isSeparated() && $hasGuitar) {
                    SplitGuitars::enqueue($song, $mode);
                    $this->report[] = "«{$song->title}» (#{$song->id}): faltaba dividir la guitarra; se puso en cola.";
                }

                continue;
            }

            if ($song->guitar_status === Song::STATUS_PENDING) {
                if (! QueueWatchdog::hasLiveJob(SplitGuitars::class, $song->id)) {
                    $this->resumeGuitars($song, $hasGuitar, 'estaba en cola sin trabajo');
                }

                continue;
            }

            $dead = $song->guitar_status === Song::STATUS_PROCESSING && $song->guitarsInterrupted();
            $failedByWatchdog = $song->guitar_status === Song::STATUS_FAILED;
            if (! $dead && ! $failedByWatchdog) {
                continue; // la que late, sigue
            }
            if ($this->firstTime('guitar', $song)) {
                $this->resumeGuitars($song, $hasGuitar, $dead ? 'se estaba dividiendo' : 'se había interrumpido');
            } elseif ($dead) {
                QueueWatchdog::abortGuitars($song, self::GUITAR_GAVE_UP);
                $this->report[] = "«{$song->title}» (#{$song->id}): la división de la guitarra se interrumpió otra vez; queda con error y Reintentar.";
            }
        }
    }

    private function resumeGuitars(Song $song, bool $hasGuitar, string $why): void
    {
        if ($song->guitar_pid) {
            QueueWatchdog::killTree($song->guitar_pid, QueueWatchdog::pathNeedle($song));
        }
        QueueWatchdog::deleteDirectory($song->directory().'/guitarras');
        Cache::forget(SplitGuitars::beatKey($song->id));

        if (! $song->isSeparated() || ! $hasGuitar) {
            QueueWatchdog::abortGuitars($song, 'No se puede reanudar la división: la canción ya no tiene la pista de guitarra entera. Vuelve a separarla.');
            $this->report[] = "«{$song->title}» (#{$song->id}): no se puede reanudar la división de la guitarra.";

            return;
        }
        Song::whereKey($song->id)->update(['guitar_pid' => null]);
        SplitGuitars::enqueue($song->fresh(), $song->guitar_split);
        if (! QueueWatchdog::gpuJobAlive()) {
            QueueWatchdog::releaseLock(QueueWatchdog::SEPARATION_LOCK);
        }
        $this->report[] = "«{$song->title}» (#{$song->id}): {$why}; se reanuda la división de la guitarra.";
    }

    // ----- Acordes -----

    private function chords(): void
    {
        // Esperaban a una separación que ya terminó (bien o mal).
        foreach (Song::where('chords_status', Song::CHORDS_WAITING)->get() as $song) {
            if (! $song->isSeparating()) {
                $song->releaseWaitingChords($song->status === Song::STATUS_CANCELED);
                $this->queued["chords:{$song->id}"] = true;
                $this->report[] = "«{$song->title}» (#{$song->id}): los acordes esperaban a una separación ya terminada; se lanzaron.";
            }
        }

        $stale = now()->subSeconds(QueueWatchdog::STALE_AFTER);
        $dead = Song::where('chords_status', Song::STATUS_PROCESSING)
            ->where(fn ($q) => $q->where('chords_heartbeat_at', '<', $stale)
                ->orWhere(fn ($q) => $q->whereNull('chords_heartbeat_at')->where('chords_started_at', '<', $stale)))
            ->get();
        $interrupted = Song::where('chords_status', Song::STATUS_FAILED)
            ->where('chords_error', QueueWatchdog::CHORDS_INTERRUPTED)
            ->where('chords_finished_at', '>=', now()->subHours(self::RECENT_HOURS))
            ->get();
        foreach ($dead->merge($interrupted) as $song) {
            if ($this->firstTime('chords', $song)) {
                if ($song->chords_pid) {
                    QueueWatchdog::killTree($song->chords_pid, QueueWatchdog::pathNeedle($song));
                }
                QueueWatchdog::forgetJobs(AnalyzeChords::class, $song->id);
                Song::whereKey($song->id)->update(['chords_pid' => null, 'chords_heartbeat_at' => null]);
                if ($song->chords_status === Song::STATUS_PROCESSING) {
                    QueueWatchdog::releaseLock(QueueWatchdog::CHORDS_LOCK);
                }
                $song->fresh()->queueChordAnalysis();
                $this->queued["chords:{$song->id}"] = true;
                $this->report[] = "«{$song->title}» (#{$song->id}): se reanuda el análisis de acordes.";
            } elseif ($song->chords_status === Song::STATUS_PROCESSING) {
                QueueWatchdog::abortChords($song, self::CHORDS_GAVE_UP);
                $this->report[] = "«{$song->title}» (#{$song->id}): los acordes se interrumpieron otra vez; quedan con error.";
            }
        }

        foreach (Song::where('chords_status', Song::STATUS_PENDING)->get() as $song) {
            if (! isset($this->queued["chords:{$song->id}"]) && ! QueueWatchdog::hasLiveJob(AnalyzeChords::class, $song->id)) {
                QueueWatchdog::forgetJobs(AnalyzeChords::class, $song->id);
                AnalyzeChords::dispatch($song);
                $this->report[] = "«{$song->title}» (#{$song->id}): los acordes estaban en cola sin trabajo; se volvieron a encolar.";
            }
        }
    }

    // ----- Descargas de YouTube -----

    private function downloads(): void
    {
        $stale = now()->subSeconds(QueueWatchdog::STALE_AFTER);
        $dead = Song::where('download_status', Song::STATUS_PROCESSING)
            ->where(fn ($q) => $q->where('download_heartbeat_at', '<', $stale)->orWhereNull('download_heartbeat_at'))
            ->get();
        $interrupted = Song::where('download_status', Song::STATUS_FAILED)
            ->where('download_error', QueueWatchdog::DOWNLOAD_INTERRUPTED)
            ->where('updated_at', '>=', now()->subHours(self::RECENT_HOURS))
            ->get();
        foreach ($dead->merge($interrupted) as $song) {
            if ($this->firstTime('download', $song)) {
                // Mata el proceso si vive, borra lo descargado a medias y libera la cola.
                QueueWatchdog::abortDownload($song, QueueWatchdog::DOWNLOAD_INTERRUPTED, Song::STATUS_PENDING);
                Song::whereKey($song->id)->update(['download_error' => null, 'download_progress' => 0]);
                DownloadYoutube::dispatch($song->fresh());
                $this->queued["download:{$song->id}"] = true;
                $this->report[] = "«{$song->title}» (#{$song->id}): se reanuda la descarga.";
            } elseif ($song->download_status === Song::STATUS_PROCESSING) {
                QueueWatchdog::abortDownload($song, self::DOWNLOAD_GAVE_UP);
                $this->report[] = "«{$song->title}» (#{$song->id}): la descarga se interrumpió otra vez; queda con error.";
            }
        }

        foreach (Song::where('download_status', Song::STATUS_PENDING)->get() as $song) {
            if (! isset($this->queued["download:{$song->id}"]) && ! QueueWatchdog::hasLiveJob(DownloadYoutube::class, $song->id)) {
                QueueWatchdog::forgetJobs(DownloadYoutube::class, $song->id);
                DownloadYoutube::dispatch($song);
                $this->report[] = "«{$song->title}» (#{$song->id}): la descarga estaba en cola sin trabajo; se volvió a encolar.";
            }
        }
    }

    // ----- Videos de YouTube -----

    /** Videos que se bajaban cuando se cerró el worker, o en cola sin trabajo: se vuelven a encolar (una vez). */
    private function videos(): void
    {
        $songs = Song::whereIn('video_status', [Song::STATUS_PENDING, Song::STATUS_PROCESSING])->get();
        foreach ($songs as $song) {
            if (QueueWatchdog::hasLiveJob(DownloadYoutubeVideo::class, $song->id)) {
                continue;
            }
            QueueWatchdog::forgetJobs(DownloadYoutubeVideo::class, $song->id);
            if ($song->video_status === Song::STATUS_PROCESSING && ! $this->firstTime('video', $song)) {
                Song::whereKey($song->id)->update(['video_status' => Song::STATUS_FAILED, 'video_error' => 'La descarga del video se interrumpió otra vez. Pulsa Reintentar.']);
                $this->report[] = "«{$song->title}» (#{$song->id}): el video se interrumpió otra vez; queda con error.";

                continue;
            }
            Song::whereKey($song->id)->update(['video_status' => Song::STATUS_PENDING]);
            DownloadYoutubeVideo::dispatch($song->fresh());
            $this->report[] = "«{$song->title}» (#{$song->id}): se vuelve a encolar el video.";
        }
    }

    /** ¿Es la primera vez que se reanuda este paso? (y lo apunta) */
    private function firstTime(string $step, Song $song): bool
    {
        return Cache::add("recovery:{$step}:{$song->id}", true, now()->addHours(self::REMEMBER_HOURS));
    }
}
