<?php

// Escribe un WAV PCM de 24 bits estéreo de verdad (un seno de 440 Hz a −6 dBFS),
// para que los procesos falsos de los tests generen audio que FFmpeg pueda leer.
if (! function_exists('acr_write_wav24')) {
    function acr_write_wav24(string $path, float $seconds = 0.5, int $rate = 44100): void
    {
        $frames = (int) round($seconds * $rate);
        $data = '';
        for ($i = 0; $i < $frames; $i++) {
            $v = (int) round(sin(2 * M_PI * 440 * $i / $rate) * 0.5 * 8388607);
            $s = substr(pack('V', $v & 0xFFFFFF), 0, 3);
            $data .= $s.$s;
        }
        $header = 'RIFF'.pack('V', 36 + strlen($data)).'WAVE'
            .'fmt '.pack('VvvVVvv', 16, 1, 2, $rate, $rate * 6, 6, 24)
            .'data'.pack('V', strlen($data));
        file_put_contents($path, $header.$data);
    }
}
