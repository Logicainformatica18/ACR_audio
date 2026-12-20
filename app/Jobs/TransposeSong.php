<?php

namespace App\Jobs;

use App\Models\Song;
use App\Services\PitchEngine;
use App\Services\QueueWatchdog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Afinación y cambio de tono de una canción (cola "acordes": trabaja con el
 * procesador, no con la GPU, así que no frena las separaciones).
 *
 * - pitch_action "detect": solo mide la afinación (A4 de referencia).
 * - pitch_action "transpose": mide la afinación si hace falta (para corregir
 *   a 440) y transpone todas las pistas elegidas en un solo paso. El resultado
 *   queda en la caché {canción}/tono/{versión}/ y pasa a ser pitch_version.
 * - Si falla o se cancela, la canción sigue sonando como antes.
 */
class TransposeSong implements ShouldQueue
{
    use Queueable;

    public const ACTION_DETECT = 'detect';

    public const ACTION_TRANSPOSE = 'transpose';

    public bool $deleteWhenMissingModels = true;

    public int $tries = 0;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $timeout;

    public function __construct(public Song $song)
    {
        $this->onQueue(AnalyzeChords::QUEUE);
        $this->timeout = config('audio.pitch.timeout') * 2 + 120;
    }

    /**
     * Pone en cola una acción.
     *
     * @param  array<int, string>|null  $stems
     */
    public static function enqueue(Song $song, string $action, ?int $semitones = null, ?bool $fix = null, ?array $stems = null): void
    {
        QueueWatchdog::forgetJobs(self::class, $song->id);
        Cache::forget(self::progressKey($song->id));
        $update = ['pitch_action' => $action, 'pitch_status' => Song::STATUS_PENDING, 'pitch_error' => null];
        if ($action === self::ACTION_TRANSPOSE) {
            $update += ['pitch_semitones' => $semitones ?? 0, 'pitch_fix' => (bool) $fix, 'pitch_stems' => $stems];
        }
        $song->update($update);
        self::dispatch($song);
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('pitch-engine'))
                ->shared()
                ->releaseAfter(5)
                ->expireAfter(config('audio.pitch.timeout') * 2 + 300),
        ];
    }

    public static function progressKey(int $songId): string
    {
        return "pitch-progress:{$songId}";
    }

    public function handle(PitchEngine $engine): void
    {
        $song = $this->song->fresh();
        if (! $song || $song->pitch_status !== Song::STATUS_PENDING) {
            return; // borrada, cancelada o ya hecha
        }
        if ($problem = $engine->problem()) {
            $this->markFailed($song, $problem);

            return;
        }
        $files = $engine->inputs($song);
        if ($files === []) {
            $this->markFailed($song, 'No se encuentra el audio de la canción.');

            return;
        }
        $started = Song::whereKey($song->id)->where('pitch_status', Song::STATUS_PENDING)
            ->update(['pitch_status' => Song::STATUS_PROCESSING, 'pitch_error' => null]);
        if ($started === 0) {
            return;
        }
        Cache::put(self::progressKey($song->id), 0, now()->addHours(2));

        $transpose = $song->pitch_action === self::ACTION_TRANSPOSE;
        $timeout = (int) config('audio.pitch.timeout');

        // 1) Afinación: siempre en "detectar"; al transponer, solo si hay que corregir y no se conoce.
        $detected = false;
        if (! $transpose || ($song->pitch_fix && $song->tuning_cents === null)) {
            $state = $this->run($song, $engine->detectProcess($files, $timeout), $transpose ? [0, 15] : [0, 100]);
            if ($state === null) {
                return;
            }
            $tuning = $state['tuning'] ?? null;
            if (! is_array($tuning) || ! is_numeric($tuning['cents'] ?? null)) {
                $this->markFailed($song, $state['error'] ?? 'No se pudo medir la afinación.');

                return;
            }
            $song->forceFill([
                'tuning_cents' => round((float) $tuning['cents'], 1),
                'tuning_hz' => round((float) ($tuning['hz'] ?? 440), 2),
                'tuning_confidence' => round(max(0, min(1, (float) ($tuning['confianza'] ?? 0))), 2),
            ])->save();
            $detected = true;
            if (! $transpose) {
                $this->finish($song, ['pitch_status' => Song::STATUS_READY]);

                return;
            }
        }

        // 2) Transposición en un solo paso por pista.
        $song->refresh();
        $semitones = (int) $song->pitch_semitones;
        $fix = (bool) $song->pitch_fix;
        $stems = $song->pitch_stems ?? $engine->defaultStems($song);
        $stems = array_values(array_intersect($stems, array_keys($files)));
        $version = $engine->versionName($song, $semitones, $fix, $stems);

        if (! $engine->isCached($song, $version)) {
            $disk = Storage::disk('audio');
            $work = PitchEngine::versionDir($song, $version.'.tmp');
            QueueWatchdog::deleteDirectory($work);
            $disk->makeDirectory($work);
            $from = $detected ? 15 : 0;
            $state = $this->run($song, $engine->transposeProcess(
                $files, $disk->path($work), $semitones, $fix, $song->tuning_cents, $stems, $timeout,
            ), [$from, 100]);
            if ($state === null) {
                QueueWatchdog::deleteDirectory($work);

                return;
            }
            $final = PitchEngine::versionDir($song, $version);
            QueueWatchdog::deleteDirectory($final);
            rename($disk->path($work), $disk->path($final));
            $verify = $state['verify'] ?? null;
        } else {
            $verify = $song->pitch_verify_cents;
        }

        $engine->prune($song, [$version, $song->pitch_version]);
        $this->finish($song, [
            'pitch_status' => Song::STATUS_READY,
            'pitch_version' => $version,
            'pitch_verify_cents' => $verify,
        ]);
    }

    /**
     * Ejecuta el script leyendo sus eventos en vivo. Devuelve lo recogido, o
     * null si falló, se colgó o se canceló (la canción ya quedó marcada).
     *
     * @param  array{0: int, 1: int}  $range  porcentaje de la barra que ocupa este paso
     * @return array<string, mixed>|null
     */
    private function run(Song $song, Process $process, array $range): ?array
    {
        $stallAfter = (int) config('audio.pitch.stall_timeout', 180);
        $state = ['buffer' => '', 'stderr' => '', 'finished' => false, 'error' => null, 'tuning' => null, 'verify' => null];
        try {
            $process->start();
            Song::whereKey($song->id)->update(['pitch_pid' => $process->getPid()]);
            $lastActivity = microtime(true);
            $lastCheck = 0.0;
            while (true) {
                $running = $process->isRunning();
                $state['stderr'] = substr($state['stderr'].$process->getIncrementalErrorOutput(), -8000);
                $out = $process->getIncrementalOutput();
                $now = microtime(true);
                if ($out !== '') {
                    $lastActivity = $now;
                    $state['buffer'] .= $out;
                    while (($pos = strpos($state['buffer'], "\n")) !== false) {
                        $line = trim(substr($state['buffer'], 0, $pos));
                        $state['buffer'] = substr($state['buffer'], $pos + 1);
                        $this->handleLine($line, $song, $range, $state);
                    }
                }
                if (! $running) {
                    break;
                }
                if ($now - $lastCheck >= 1) {
                    $lastCheck = $now;
                    if (Song::whereKey($song->id)->value('pitch_status') !== Song::STATUS_PROCESSING) {
                        $process->stop(2); // cancelada o canción borrada

                        $this->finish($song, []);

                        return null;
                    }
                }
                if ($now - $lastActivity > $stallAfter) {
                    $process->stop(2);
                    $this->markFailed($song, "El cambio de tono se colgó: no avanzó en {$stallAfter} s. Vuelve a intentarlo.");

                    return null;
                }
                $process->checkTimeout();
                usleep(200_000);
            }
        } catch (ProcessTimedOutException) {
            $this->markFailed($song, 'Superó el tiempo máximo ('.round($process->getTimeout() / 60).' min). Puedes subir PITCH_TIMEOUT en el .env.');

            return null;
        }
        if (trim($state['buffer']) !== '') {
            $this->handleLine(trim($state['buffer']), $song, $range, $state);
        }
        if (! $process->isSuccessful() || ! $state['finished']) {
            $this->markFailed($song, $state['error'] ?? self::lastLine($state['stderr']) ?? 'El motor de tono terminó con el código '.$process->getExitCode().'.');

            return null;
        }

        return $state;
    }

    /** @param  array{0: int, 1: int}  $range */
    private function handleLine(string $line, Song $song, array $range, array &$state): void
    {
        $event = json_decode($line, true);
        if (! is_array($event) || ! isset($event['tipo'])) {
            return;
        }
        switch ($event['tipo']) {
            case 'progreso':
                $pct = max(0, min(100, (int) ($event['pct'] ?? 0)));
                $global = (int) round($range[0] + ($range[1] - $range[0]) * $pct / 100);
                Cache::put(self::progressKey($song->id), min(99, $global), now()->addHours(2));
                break;
            case 'afinacion':
                $state['tuning'] = $event;
                break;
            case 'verificacion':
                $state['verify'] = is_numeric($event['cents'] ?? null) ? round((float) $event['cents'], 1) : null;
                break;
            case 'error':
                $state['error'] = Str::limit((string) ($event['mensaje'] ?? 'Error desconocido'), 480);
                break;
            case 'fin':
                $state['finished'] = true;
                break;
        }
    }

    public function failed(?Throwable $e): void
    {
        $song = $this->song->fresh();
        if ($song && $song->pitchBusy()) {
            $this->markFailed($song, 'Error inesperado: '.Str::limit($e?->getMessage() ?? 'desconocido', 400));
        }
    }

    /** @param  array<string, mixed>  $update */
    private function finish(Song $song, array $update): void
    {
        $query = Song::whereKey($song->id);
        if (isset($update['pitch_status'])) {
            $query->where('pitch_status', Song::STATUS_PROCESSING); // solo si nadie lo canceló
        }
        $query->update([...$update, 'pitch_pid' => null]);
        Cache::forget(self::progressKey($song->id));
    }

    private function markFailed(Song $song, string $error): void
    {
        Song::whereKey($song->id)->update([
            'pitch_status' => Song::STATUS_FAILED,
            'pitch_error' => Str::limit($error, 490),
            'pitch_pid' => null,
        ]);
        Cache::forget(self::progressKey($song->id));
    }

    private static function lastLine(string $text): ?string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));

        return $lines !== [] ? Str::limit(end($lines), 480) : null;
    }
}
