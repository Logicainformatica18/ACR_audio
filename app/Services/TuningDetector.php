<?php

namespace App\Services;

use App\Models\Song;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Envoltorio de tools/afinacion/afinacion.py (detección de la afinación de
 * referencia, A4). Usa el Python del motor de acordes. El script escribe una
 * línea JSON por evento:
 *   {"tipo":"progreso","pct":35}
 *   {"tipo":"afinacion","cents":12.3,"hz":443.1,"confianza":0.8,...}
 *   {"tipo":"fin"}  /  {"tipo":"error","mensaje":"..."}
 *
 * El cambio de tono no pasa por aquí: se hace en el navegador, en tiempo real.
 */
class TuningDetector
{
    public function python(): ?string
    {
        return ChordEngine::resolve(config('audio.tuning.python') ?: config('audio.chords.python'));
    }

    public function script(): ?string
    {
        return ChordEngine::resolve(config('audio.tuning.script'));
    }

    /** null si todo está listo, o un mensaje explicando qué falta. */
    public function problem(): ?string
    {
        if (! $this->python() || ! is_file($this->python())) {
            return 'No se encuentra el Python del motor de acordes (lo usa también la afinación). Ejecuta instalar.bat o revisa CHORDS_PYTHON / TUNING_PYTHON en el .env.';
        }
        if (! $this->script() || ! is_file($this->script())) {
            return 'No se encuentra tools\\afinacion\\afinacion.py. Revisa TUNING_SCRIPT en el .env.';
        }

        return null;
    }

    /**
     * Pistas que se analizan: las separadas (el script descarta batería y voz)
     * o, si no está separada, el original.
     *
     * @return array<string, string> pista => ruta absoluta
     */
    public function inputs(Song $song): array
    {
        $disk = Storage::disk('audio');
        $files = [];
        foreach ($song->tracks()->get() as $track) {
            if ($track->isOriginal() === $song->isSeparated()) {
                continue; // separada: sin el original; sin separar: solo el original
            }
            if ($disk->exists($track->path())) {
                $files[$track->stem] = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $disk->path($track->path()));
            }
        }

        return $files;
    }

    /**
     * Las rutas las construye la aplicación (ids y nombres fijos) y se pasan
     * como lista de argumentos, sin shell.
     *
     * @param  array<string, string>  $files
     */
    public function process(array $files, int $timeout): Process
    {
        $pairs = array_map(fn ($stem, $path) => $stem.'='.$path, array_keys($files), array_values($files));

        return new Process([$this->python(), $this->script(), 'detectar', ...$pairs], dirname($this->script()), [
            'PYTHONUNBUFFERED' => '1',
            'PYTHONIOENCODING' => 'utf-8',
        ], null, $timeout);
    }
}
