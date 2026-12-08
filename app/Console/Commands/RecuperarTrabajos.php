<?php

namespace App\Console\Commands;

use App\Services\QueueRecovery;
use Illuminate\Console\Command;
use Throwable;

/**
 * Reanuda los pasos que quedaron a medias (ver QueueRecovery). iniciar.bat lo
 * ejecuta antes de arrancar cada worker; también se puede lanzar a mano:
 *
 *   php artisan audio:recuperar
 */
class RecuperarTrabajos extends Command
{
    protected $signature = 'audio:recuperar';

    protected $description = 'Reanuda las separaciones, guitarras, acordes y descargas que quedaron a medias';

    public function handle(): int
    {
        try {
            $done = QueueRecovery::run();
        } catch (Throwable $e) {
            // Nunca impide que arranque el worker.
            report($e);
            $this->warn('No se pudo revisar los trabajos a medias: '.$e->getMessage());

            return self::SUCCESS;
        }

        if ($done === []) {
            $this->line(' Trabajos a medias: ninguno.');
        } else {
            $this->info(' Trabajos a medias recuperados:');
            foreach ($done as $line) {
                $this->line("  - {$line}");
            }
        }

        return self::SUCCESS;
    }
}
