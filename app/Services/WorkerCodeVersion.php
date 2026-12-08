<?php

namespace App\Services;

use FilesystemIterator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Un worker de la cola carga el código PHP UNA vez y lo usa hasta cerrarse:
 * si el código cambia (una actualización), seguiría ejecutando la versión
 * vieja mezclada con clases nuevas. Cada worker apunta la "huella" del código
 * al arrancar y la compara entre trabajo y trabajo (como mucho cada 10 s);
 * si cambió, pide el reinicio de todos los workers (lo mismo que
 * «php artisan queue:restart»): terminan el trabajo en curso, se cierran y
 * iniciar.bat los vuelve a abrir a los 5 s con el código nuevo.
 */
class WorkerCodeVersion
{
    private static ?string $atStart = null;

    private static float $lastCheck = 0.0;

    /** Carpetas y archivos cuyo cambio exige reiniciar los workers. */
    private const WATCHED = ['app', 'config', 'routes', 'bootstrap/app.php', 'bootstrap/providers.php', '.env', 'composer.lock'];

    public static function fingerprint(): string
    {
        $latest = 0;
        $count = 0;
        foreach (self::WATCHED as $relative) {
            $path = base_path($relative);
            if (is_file($path)) {
                $latest = max($latest, (int) filemtime($path));
                $count++;
            } elseif (is_dir($path)) {
                $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
                foreach ($files as $file) {
                    if ($file->isFile()) {
                        $latest = max($latest, $file->getMTime());
                        $count++;
                    }
                }
            }
        }

        return "{$latest}-{$count}";
    }

    /** Se llama en cada vuelta del worker (Queue::looping). */
    public static function check(int $every = 10): void
    {
        $now = microtime(true);
        if (self::$atStart !== null && $now - self::$lastCheck < $every) {
            return;
        }
        self::$lastCheck = $now;

        $current = self::fingerprint();
        if (self::$atStart === null) {
            self::$atStart = $current;

            return;
        }
        if ($current !== self::$atStart) {
            self::$atStart = $current; // un solo aviso por cambio
            Log::info('El código de la aplicación cambió: se reinician los workers de la cola.');
            Cache::forever('illuminate:queue:restart', now()->getTimestamp());
        }
    }

    /** Solo para los tests. */
    public static function reset(): void
    {
        self::$atStart = null;
        self::$lastCheck = 0.0;
    }
}
