<?php

namespace App\Services;

/**
 * Línea «Dispositivo: cuda (GPU) · torch 2.x» que encabeza el log de cada
 * trabajo (separación, guitarra solista / rítmica y acordes), para ver de un
 * vistazo si se usó la GPU o el procesador y con qué versión de torch.
 */
class DeviceInfo
{
    public const PREFIX = 'Dispositivo:';

    public static function line(?string $device, ?string $torch, ?string $gpu = null): string
    {
        $device = $device ? strtolower($device) : 'desconocido';
        $gpu = $gpu && $device === 'cuda' ? " ({$gpu})" : '';

        return self::PREFIX." {$device}{$gpu} · torch ".($torch ?: 'desconocida');
    }

    /** De la salida de audio-separator: «PyTorch Version: …» y «setting Torch device to CUDA». */
    public static function fromSeparatorOutput(string $output): string
    {
        $device = preg_match('/setting Torch device to (\w+)/i', $output, $m) ? $m[1] : null;
        $torch = preg_match('/PyTorch Version:\s*(\S+)/i', $output, $m) ? $m[1] : null;

        return self::line($device, $torch);
    }

    /** De guitarras.py: su propia línea «Dispositivo: …» (null si no llegó a escribirla). */
    public static function fromGuitarOutput(string $output): ?string
    {
        return preg_match('/^Dispositivo: .+$/m', $output, $m) ? trim($m[0]) : null;
    }
}
