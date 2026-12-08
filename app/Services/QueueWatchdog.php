<?php

namespace App\Services;

use App\Jobs\AnalyzeChords;
use App\Jobs\DownloadYoutube;
use App\Jobs\SeparateSong;
use App\Jobs\SplitGuitars;
use App\Models\Song;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Vigila los trabajos de separación y de acordes.
 *
 * Mientras un job trabaja, escribe un "latido" (heartbeat_at) cada 2 s. Si el
 * latido se detiene, el worker murió (por ejemplo, se cerró la ventana de
 * iniciar.bat) y la canción se quedaría "Procesando" para siempre, con el job
 * reservado y el bloqueo de la GPU tomado durante una hora. Este vigilante lo
 * detecta y lo arregla: termina el proceso si aún vive, marca el error, borra
 * los archivos a medias, libera el bloqueo y quita el job de la cola.
 *
 * Se ejecuta desde los workers (en cada vuelta, como mucho cada 10 s) y desde
 * las consultas de estado de la interfaz.
 */
class QueueWatchdog
{
    /** Segundos sin latido para dar un trabajo por muerto. */
    public const STALE_AFTER = 30;

    public const SEPARATION_LOCK = 'audio-separator';

    public const CHORDS_LOCK = 'chord-engine';

    /** Segundos sin latido para dar por muerta una división de guitarra (como Song::guitarsInterrupted). */
    public const GUITAR_STALE_AFTER = 90;

    /** Un trabajo reservado hace más que esto cuya canción sigue "en cola": su worker murió. */
    public const DEAD_RESERVATION_AFTER = 60;

    // Errores que pone el vigilante (QueueRecovery los reconoce para reanudar ese paso).
    public const SEPARATION_INTERRUPTED = 'La separación se interrumpió: el proceso dejó de responder (¿se cerró la ventana «1 SEPARACION» de iniciar.bat?). Pulsa Reintentar.';

    public const CHORDS_INTERRUPTED = 'El análisis se interrumpió: el proceso dejó de responder (¿se cerró la ventana «2 ACORDES»?). Pulsa «Volver a analizar».';

    public const DOWNLOAD_INTERRUPTED = 'La descarga se interrumpió: el proceso dejó de responder (¿se cerró la ventana «3 DESCARGAS» de iniciar.bat?). Pulsa Reintentar.';

    public const GUITAR_INTERRUPTED = 'La división de la guitarra se interrumpió: el proceso dejó de responder (¿se cerró la ventana «1 SEPARACION» de iniciar.bat?). Pulsa Reintentar.';

    /** Revisa todo, como mucho una vez cada $every segundos. */
    public static function checkThrottled(int $every = 10): void
    {
        if (Cache::add('queue-watchdog', true, $every)) {
            self::check();
            // De paso, vacía la papelera (canciones borradas hace más de un minuto).
            Song::purgeTrashed();
        }
    }

    public static function check(): void
    {
        $limit = now()->subSeconds(self::STALE_AFTER);

        $deadSeparations = Song::where('status', Song::STATUS_PROCESSING)
            ->where(fn ($q) => $q->where('heartbeat_at', '<', $limit)
                ->orWhere(fn ($q) => $q->whereNull('heartbeat_at')->where('started_at', '<', $limit)))
            ->get();
        foreach ($deadSeparations as $song) {
            Log::warning("Vigilante: la separación de la canción {$song->id} dejó de responder; se marca como error.");
            self::abortSeparation($song, Song::STATUS_FAILED, self::SEPARATION_INTERRUPTED);
        }

        $deadChords = Song::where('chords_status', Song::STATUS_PROCESSING)
            ->where(fn ($q) => $q->where('chords_heartbeat_at', '<', $limit)
                ->orWhere(fn ($q) => $q->whereNull('chords_heartbeat_at')->where('chords_started_at', '<', $limit)))
            ->get();
        $deadDownloads = Song::where('download_status', Song::STATUS_PROCESSING)
            ->where(fn ($q) => $q->where('download_heartbeat_at', '<', $limit)->orWhereNull('download_heartbeat_at'))
            ->get();
        foreach ($deadDownloads as $song) {
            Log::warning("Vigilante: la descarga de la canción {$song->id} dejó de responder; se marca como error.");
            self::abortDownload($song, self::DOWNLOAD_INTERRUPTED);
        }

        foreach ($deadChords as $song) {
            Log::warning("Vigilante: el análisis de acordes de la canción {$song->id} dejó de responder; se marca como error.");
            self::abortChords($song, self::CHORDS_INTERRUPTED);
        }

        // División de la guitarra: su latido va en la caché (SplitGuitars::beatKey).
        foreach (Song::where('guitar_status', Song::STATUS_PROCESSING)->get() as $song) {
            if ($song->guitarsInterrupted()) {
                Log::warning("Vigilante: la división de la guitarra de la canción {$song->id} dejó de responder; se marca como error.");
                self::abortGuitars($song, self::GUITAR_INTERRUPTED);
            }
        }
    }

    /**
     * Detiene una división de guitarra muerta o colgada (mata el proceso de
     * Python si sigue vivo), borra lo hecho a medias y la deja con error y el
     * botón Reintentar. La canción conserva su guitarra entera.
     */
    public static function abortGuitars(Song $song, string $error, string $status = Song::STATUS_FAILED): void
    {
        if ($song->guitar_pid) {
            self::killTree($song->guitar_pid, self::pathNeedle($song));
        }
        self::deleteDirectory($song->directory().'/guitarras');
        Song::whereKey($song->id)->update(['guitar_status' => $status, 'guitar_error' => $error, 'guitar_pid' => null]);
        Cache::forget(SplitGuitars::progressKey($song->id));
        Cache::forget(SplitGuitars::beatKey($song->id));
        self::forgetJobs(SplitGuitars::class, $song->id);
        if (! self::gpuJobAlive()) {
            self::releaseLock(self::SEPARATION_LOCK);
        }
    }

    /** ¿Hay una separación o una división de guitarra latiendo ahora mismo? (comparten la GPU) */
    public static function gpuJobAlive(): bool
    {
        $limit = now()->subSeconds(self::STALE_AFTER);
        if (Song::where('status', Song::STATUS_PROCESSING)->where('heartbeat_at', '>=', $limit)->exists()) {
            return true;
        }

        return Song::where('guitar_status', Song::STATUS_PROCESSING)->get()
            ->contains(fn (Song $song) => ! $song->guitarsInterrupted());
    }

    /**
     * ¿Hay en la cola un trabajo vivo de esa clase para esa canción? Uno
     * reservado hace más de DEAD_RESERVATION_AFTER s no cuenta: su worker se
     * cerró antes de empezarlo de verdad. Sin cola de base de datos, se supone que sí.
     */
    public static function hasLiveJob(string $jobClass, int $songId): bool
    {
        if (config('queue.default') !== 'database') {
            return true;
        }
        $table = config('queue.connections.database.table', 'jobs');
        $deadBefore = now()->subSeconds(self::DEAD_RESERVATION_AFTER)->getTimestamp();
        foreach (DB::table($table)->get(['payload', 'reserved_at']) as $row) {
            if (self::jobSongId($row->payload, $jobClass) === $songId
                && ($row->reserved_at === null || (int) $row->reserved_at >= $deadBefore)) {
                return true;
            }
        }

        return false;
    }

    /** Id de la canción de un trabajo de la cola de esa clase (null si es de otra clase). */
    private static function jobSongId(string $payload, string $jobClass): ?int
    {
        $payload = json_decode($payload, true);
        if (($payload['displayName'] ?? null) !== $jobClass) {
            return null;
        }
        // El modelo va serializado como ModelIdentifier: ...App\Models\Song";s:2:"id";i:12;
        $command = (string) ($payload['data']['command'] ?? '');

        return preg_match('/App\\\\Models\\\\Song";s:2:"id";i:(\d+);/', $command, $m) ? (int) $m[1] : null;
    }

    /**
     * Detiene de verdad una separación (si el proceso sigue vivo) y deja todo
     * limpio: estado final, archivos a medias, bloqueo y job de la cola.
     */
    public static function abortSeparation(Song $song, string $status, string $error): void
    {
        if ($song->process_pid) {
            self::killTree($song->process_pid, self::pathNeedle($song));
        }

        self::deleteDirectory($song->directory().'/work');

        Song::whereKey($song->id)->update([
            'status' => $status,
            'error' => $error,
            'finished_at' => now(),
            'process_pid' => null,
            'heartbeat_at' => null,
        ]);
        Cache::forget(SeparateSong::progressKey($song->id));
        self::forgetJobs(SeparateSong::class, $song->id);
        self::releaseLock(self::SEPARATION_LOCK);

        // Acordes que esperaban por esta separación.
        $song->releaseWaitingChords($status === Song::STATUS_CANCELED);
    }

    public static function abortChords(Song $song, string $error, string $status = Song::STATUS_FAILED): void
    {
        if ($song->chords_pid) {
            self::killTree($song->chords_pid, self::pathNeedle($song));
        }
        if ($status === Song::STATUS_CANCELED) {
            // Los acordes a medias de un análisis cancelado se descartan (los editados a mano no).
            $song->chords()->where('edited', false)->delete();
        }
        Song::whereKey($song->id)->update([
            'chords_status' => $status,
            'chords_error' => $error,
            'chords_finished_at' => now(),
            'chords_pid' => null,
            'chords_heartbeat_at' => null,
        ]);
        self::forgetJobs(AnalyzeChords::class, $song->id);
        self::releaseLock(self::CHORDS_LOCK);
    }

    /**
     * Borra una carpeta del disco "audio" reintentando unos segundos: en
     * Windows, un proceso recién terminado tarda un momento en soltar sus
     * archivos y el primer intento puede fallar sin avisar.
     */
    public static function deleteDirectory(string $path, float $seconds = 5): bool
    {
        $disk = Storage::disk('audio');
        $deadline = microtime(true) + $seconds;
        do {
            $disk->deleteDirectory($path);
            if (! $disk->exists($path)) {
                return true;
            }
            usleep(250_000);
        } while (microtime(true) < $deadline);

        Log::warning("No se pudo borrar la carpeta {$path} (algún archivo sigue en uso).");

        return false;
    }

    /** Detiene una descarga (si el proceso sigue vivo) y borra lo descargado a medias. */
    public static function abortDownload(Song $song, string $error, string $status = Song::STATUS_FAILED): void
    {
        if ($song->download_pid) {
            self::killTree($song->download_pid, self::pathNeedle($song));
        }
        $disk = Storage::disk('audio');
        foreach ($disk->files($song->directory()) as $file) {
            if (str_starts_with(basename($file), 'original.')) {
                $disk->delete($file);
            }
        }
        Song::whereKey($song->id)->update([
            'download_status' => $status,
            'download_error' => $error,
            'download_pid' => null,
            'download_heartbeat_at' => null,
        ]);
        self::forgetJobs(DownloadYoutube::class, $song->id);
        self::releaseLock(DownloadYoutube::LOCK);
    }

    /** Texto que debe aparecer en la línea de comandos del proceso: la carpeta de la canción. */
    public static function pathNeedle(Song $song): string
    {
        return str_replace('/', DIRECTORY_SEPARATOR, $song->directory()).DIRECTORY_SEPARATOR;
    }

    /**
     * Termina un proceso y todos sus hijos, SOLO si su línea de comandos
     * contiene $needle (la carpeta de la canción). Así nunca se mata otro
     * programa que haya reutilizado ese PID.
     */
    public static function killTree(int $pid, string $needle): bool
    {
        if ($pid <= 0) {
            return false;
        }

        try {
            if (DIRECTORY_SEPARATOR === '\\') {
                $query = new Process(['powershell', '-NoProfile', '-NonInteractive', '-Command',
                    "(Get-CimInstance Win32_Process -Filter 'ProcessId={$pid}').CommandLine"]);
                $query->setTimeout(20)->run();
                $commandLine = $query->getOutput();
            } else {
                $commandLine = @file_get_contents("/proc/{$pid}/cmdline") ?: '';
                $commandLine = str_replace("\0", ' ', $commandLine);
            }

            if ($commandLine === '' || ! str_contains($commandLine, $needle)) {
                return false; // ya no existe, o es otro programa
            }

            $kill = DIRECTORY_SEPARATOR === '\\'
                ? new Process(['taskkill', '/F', '/T', '/PID', (string) $pid])
                : new Process(['kill', '-9', (string) $pid]);
            $kill->setTimeout(20)->run();

            return $kill->isSuccessful();
        } catch (Throwable $e) {
            Log::warning("No se pudo terminar el proceso {$pid}: {$e->getMessage()}");

            return false;
        }
    }

    /** Libera el bloqueo de WithoutOverlapping que dejó un trabajo muerto. */
    public static function releaseLock(string $key): void
    {
        Cache::lock('laravel-queue-overlap:'.$key)->forceRelease();
    }

    /** Quita de la cola los trabajos de esa clase para esa canción. */
    public static function forgetJobs(string $jobClass, int $songId): void
    {
        if (config('queue.default') !== 'database') {
            return;
        }

        $table = config('queue.connections.database.table', 'jobs');
        foreach (DB::table($table)->get(['id', 'payload']) as $row) {
            $payload = json_decode($row->payload, true);
            if (($payload['displayName'] ?? null) !== $jobClass) {
                continue;
            }
            // El modelo va serializado como ModelIdentifier: ...App\Models\Song";s:2:"id";i:12;
            $command = (string) ($payload['data']['command'] ?? '');
            if (preg_match('/App\\\\Models\\\\Song";s:2:"id";i:(\d+);/', $command, $m) && (int) $m[1] === $songId) {
                DB::table($table)->where('id', $row->id)->delete();
            }
        }
    }
}
