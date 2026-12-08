<?php

namespace App\Services;

/**
 * Falta de memoria (de la GPU o del sistema) en los procesos de IA.
 *
 * Pasa a veces con la RAM o la VRAM casi llenas por otros programas: CUDA
 * responde «fatal : Memory allocation failure» o torch «CUDA out of memory».
 * Los trabajos de la cola lo reconocen en la salida del proceso, reintentan
 * una vez (al terminar el proceso se libera su memoria) y, si se repite,
 * muestran MESSAGE en vez del error técnico.
 */
final class GpuMemory
{
    public const MESSAGE = 'Memoria insuficiente: cierra otros programas (juegos, editores de vídeo, pestañas pesadas del navegador) y pulsa Reintentar. Se intentó dos veces.';

    public const RETRY_NOTE = '[ACR] Memoria insuficiente en la GPU: se libera la memoria y se reintenta una vez.';

    private const PATTERNS = [
        '/memory allocation failure/i',
        '/CUDA out of memory/i',
        '/OutOfMemoryError/',
        '/CUBLAS_STATUS_ALLOC_FAILED/',
        '/cudaErrorMemoryAllocation/',
        '/CUDA error: out of memory/i',
        '/not enough memory: you tried to allocate/i',
    ];

    /** ¿La salida del proceso indica que se quedó sin memoria? */
    public static function isOutOfMemory(string $output): bool
    {
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $output)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Da tiempo a que el controlador recupere la memoria del proceso que acaba
     * de terminar (la VRAM se libera al cerrarse, no al instante) y libera lo
     * que PHP tenga retenido. Segundos configurables con GPU_RETRY_WAIT.
     */
    public static function release(): void
    {
        gc_collect_cycles();
        $seconds = (int) config('audio.gpu_retry_wait', 5);
        if ($seconds > 0) {
            sleep($seconds);
        }
    }
}
