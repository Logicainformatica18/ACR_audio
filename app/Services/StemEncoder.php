<?php

namespace App\Services;

use Symfony\Component\Process\Process;
use Throwable;

/**
 * Formato final de las pistas separadas (decisiones A1–A6).
 *
 * El procesamiento interno (audio-separator y guitarras.py) escribe WAV en la
 * carpeta de trabajo; al guardar cada pista se codifica a FLAC de 16 bits con
 * FFmpeg, sin dither. Los originales NO pasan por aquí: se guardan como llegan.
 *
 * Con SEPARATOR_OUTPUT_FORMAT=WAV las pistas se quedan en WAV, tal cual.
 */
class StemEncoder
{
    /** ¿Las pistas finales van en FLAC de 16 bits? (si no, el WAV de trabajo tal cual) */
    public static function enabled(): bool
    {
        return strtoupper((string) config('audio.separator.output_format', 'FLAC')) !== 'WAV';
    }

    /**
     * Codifica $source en FLAC de 16 bits en $target. Escribe primero en un
     * archivo temporal y comprueba el resultado (FLAC, 16 bits, misma duración)
     * antes de dejarlo en su sitio: si algo falla, $target no se toca.
     *
     * @return string|null null si salió bien; si no, el motivo
     */
    public static function toFlac16(string $source, string $target): ?string
    {
        $tmp = $target.'.tmp.flac';
        self::remove($tmp);
        try {
            // -sample_fmt s16 sin dither: el conversor de FFmpeg no añade dither si no
            // se le pide (dither_method=0 por defecto). Las pistas de htdemucs ya son
            // de 16 bits efectivos, así que en ellas no se pierde nada.
            $process = new Process(['ffmpeg', '-nostdin', '-v', 'error', '-y', '-i', $source,
                '-map', '0:a:0', '-map_metadata', '-1', '-c:a', 'flac', '-compression_level', '8', '-sample_fmt', 's16', $tmp]);
            $process->setTimeout(600)->run();
            if (! $process->isSuccessful() || ! is_file($tmp)) {
                self::remove($tmp);

                return 'FFmpeg no pudo codificar a FLAC: '.trim(substr($process->getErrorOutput(), -300));
            }

            $before = self::probe($source);
            $after = self::probe($tmp);
            if (! $after || $after['codec'] !== 'flac' || $after['bits'] !== 16) {
                self::remove($tmp);

                return 'El FLAC generado no es de 16 bits.';
            }
            if (! $before || abs($before['duration'] - $after['duration']) > 0.05) {
                self::remove($tmp);

                return 'El FLAC generado no dura lo mismo que la pista.';
            }

            if (is_file($target) && ! @unlink($target)) {
                self::remove($tmp);

                return 'No se pudo reemplazar el archivo (¿está en uso?).';
            }
            if (! @rename($tmp, $target)) {
                self::remove($tmp);

                return 'No se pudo guardar el FLAC.';
            }

            return null;
        } catch (Throwable $e) {
            self::remove($tmp);

            return $e->getMessage();
        }
    }

    private static function remove(string $file): void
    {
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /** ¿Ya es FLAC de 16 bits? */
    public static function isFlac16(string $file): bool
    {
        $info = self::probe($file);

        return $info !== null && $info['codec'] === 'flac' && $info['bits'] === 16;
    }

    /** @return array{codec: string, bits: int, duration: float}|null */
    public static function probe(string $file): ?array
    {
        $process = new Process(['ffprobe', '-v', 'error', '-select_streams', 'a:0',
            '-show_entries', 'stream=codec_name,sample_fmt,bits_per_raw_sample,bits_per_sample:format=duration', '-of', 'json', $file]);
        $process->setTimeout(60);
        try {
            $process->run();
        } catch (Throwable) {
            return null;
        }
        $data = json_decode($process->getOutput(), true);
        $stream = $data['streams'][0] ?? null;
        if (! $process->isSuccessful() || ! $stream || ! isset($data['format']['duration'])) {
            return null;
        }
        $bits = (int) ($stream['bits_per_raw_sample'] ?? 0) ?: (int) ($stream['bits_per_sample'] ?? 0);
        if ($bits === 0) {
            $bits = match ($stream['sample_fmt'] ?? '') {
                's16', 's16p' => 16,
                's32', 's32p' => 32,
                'flt', 'fltp' => 32,
                default => 0,
            };
        }

        return ['codec' => (string) $stream['codec_name'], 'bits' => $bits, 'duration' => (float) $data['format']['duration']];
    }
}
