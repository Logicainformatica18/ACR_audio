<?php

namespace App\Jobs;

use App\Models\Song;
use App\Services\QueueWatchdog;
use App\Services\TuningDetector;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Throwable;

/**
 * Mide la afinación de referencia (A4) de una canción (cola "acordes": usa el
 * procesador, no la GPU). Guarda los cents, los Hz y la confianza; el
 * mezclador los usa para "Corregir a 440" y para el análisis de acordes.
 */
class DetectTuning implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 0;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $timeout;

    public function __construct(public Song $song)
    {
        $this->onQueue(AnalyzeChords::QUEUE);
        $this->timeout = config('audio.tuning.timeout') + 60;
    }

    public static function enqueue(Song $song): void
    {
        QueueWatchdog::forgetJobs(self::class, $song->id);
        Cache::forget(self::progressKey($song->id));
        $song->update(['tuning_status' => Song::STATUS_PENDING, 'tuning_error' => null]);
        self::dispatch($song);
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('tuning-detector'))
                ->shared()
                ->releaseAfter(5)
                ->expireAfter(config('audio.tuning.timeout') + 120),
        ];
    }

    public static function progressKey(int $songId): string
    {
        return "tuning-progress:{$songId}";
    }

    public function handle(TuningDetector $detector): void
    {
        $song = $this->song->fresh();
        if (! $song || $song->tuning_status !== Song::STATUS_PENDING) {
            return; // borrada, cancelada o ya hecha
        }
        if ($problem = $detector->problem()) {
            $this->markFailed($song, $problem);

            return;
        }
        $files = $detector->inputs($song);
        if ($files === []) {
            $this->markFailed($song, 'No se encuentra el audio de la canción.');

            return;
        }
        $started = Song::whereKey($song->id)->where('tuning_status', Song::STATUS_PENDING)
            ->update(['tuning_status' => Song::STATUS_PROCESSING, 'tuning_error' => null]);
        if ($started === 0) {
            return;
        }

        $timeout = (int) config('audio.tuning.timeout');
        $stallAfter = (int) config('audio.tuning.stall_timeout', 180);
        $process = $detector->process($files, $timeout);
        $buffer = '';
        $stderr = '';
        $tuning = null;
        $error = null;
        $finished = false;

        try {
            $process->start();
            Song::whereKey($song->id)->update(['tuning_pid' => $process->getPid()]);
            $lastActivity = microtime(true);
            $lastCheck = 0.0;
            while (true) {
                $running = $process->isRunning();
                $stderr = substr($stderr.$process->getIncrementalErrorOutput(), -8000);
                $out = $process->getIncrementalOutput();
                $now = microtime(true);
                if ($out !== '') {
                    $lastActivity = $now;
                    $buffer .= $out;
                }
                while (($pos = strpos($buffer, "\n")) !== false || (! $running && trim($buffer) !== '')) {
                    $line = trim($pos !== false ? substr($buffer, 0, $pos) : $buffer);
                    $buffer = $pos !== false ? substr($buffer, $pos + 1) : '';
                    $event = json_decode($line, true);
                    match ($event['tipo'] ?? null) {
                        'progreso' => Cache::put(self::progressKey($song->id), min(99, max(0, (int) ($event['pct'] ?? 0))), now()->addHour()),
                        'afinacion' => $tuning = $event,
                        'error' => $error = Str::limit((string) ($event['mensaje'] ?? 'Error desconocido'), 480),
                        'fin' => $finished = true,
                        default => null,
                    };
                }
                if (! $running) {
                    break;
                }
                if ($now - $lastCheck >= 1) {
                    $lastCheck = $now;
                    if (Song::whereKey($song->id)->value('tuning_status') !== Song::STATUS_PROCESSING) {
                        $process->stop(2); // cancelada o canción borrada
                        $this->finish($song, []);

                        return;
                    }
                }
                if ($now - $lastActivity > $stallAfter) {
                    $process->stop(2);
                    $this->markFailed($song, "La medición de la afinación se colgó: no avanzó en {$stallAfter} s. Vuelve a intentarlo.");

                    return;
                }
                $process->checkTimeout();
                usleep(200_000);
            }
        } catch (ProcessTimedOutException) {
            $this->markFailed($song, 'Superó el tiempo máximo ('.round($timeout / 60).' min). Puedes subir TUNING_TIMEOUT en el .env.');

            return;
        }

        if (! $process->isSuccessful() || ! $finished || ! is_numeric($tuning['cents'] ?? null)) {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $stderr))));
            $this->markFailed($song, $error ?? ($lines !== [] ? Str::limit(end($lines), 480) : 'No se pudo medir la afinación.'));

            return;
        }

        $this->finish($song, [
            'tuning_status' => Song::STATUS_READY,
            'tuning_cents' => round((float) $tuning['cents'], 1),
            'tuning_hz' => round((float) ($tuning['hz'] ?? 440), 2),
            'tuning_confidence' => round(max(0, min(1, (float) ($tuning['confianza'] ?? 0))), 2),
        ]);
    }

    public function failed(?Throwable $e): void
    {
        $song = $this->song->fresh();
        if ($song && $song->tuningBusy()) {
            $this->markFailed($song, 'Error inesperado: '.Str::limit($e?->getMessage() ?? 'desconocido', 400));
        }
    }

    /** @param  array<string, mixed>  $update */
    private function finish(Song $song, array $update): void
    {
        $query = Song::whereKey($song->id);
        if (isset($update['tuning_status'])) {
            $query->where('tuning_status', Song::STATUS_PROCESSING); // solo si nadie lo canceló
        }
        $query->update([...$update, 'tuning_pid' => null]);
        Cache::forget(self::progressKey($song->id));
    }

    private function markFailed(Song $song, string $error): void
    {
        Song::whereKey($song->id)->update([
            'tuning_status' => Song::STATUS_FAILED,
            'tuning_error' => Str::limit($error, 490),
            'tuning_pid' => null,
        ]);
        Cache::forget(self::progressKey($song->id));
    }
}
