<?php

namespace App\Services;

use Symfony\Component\Process\Process;

/**
 * Envoltorio de tools/separador/guitarras.py: divide la guitarra en solista
 * (guitar_lead) y rítmica (guitar_rhythm).
 *
 * Se ejecuta con el Python del separador (el python.exe junto a SEPARATOR_BIN),
 * o con GUITARS_PYTHON. Los modelos (becruily y listra92) van en
 * GUITARS_MODELS_DIR y, como los del separador, solo se descargan solos si esa
 * carpeta está dentro del proyecto (o GUITARS_AUTO_DOWNLOAD=true).
 */
class GuitarSplitter
{
    /** Pistas que genera, en este orden. */
    public const STEMS = ['guitar_rhythm', 'guitar_lead'];

    public function __construct(private Separator $separator) {}

    public function python(): ?string
    {
        $python = config('audio.guitars.python');
        if ($python) {
            return ChordEngine::resolve($python);
        }
        $bin = $this->separator->binary();

        return $bin ? dirname($bin).DIRECTORY_SEPARATOR.'python.exe' : null;
    }

    public function script(): ?string
    {
        return ChordEngine::resolve(config('audio.guitars.script'));
    }

    public function modelsDir(): ?string
    {
        return ChordEngine::resolve(config('audio.guitars.models_dir'));
    }

    public function canDownload(): bool
    {
        $flag = config('audio.guitars.auto_download');
        if ($flag !== null && $flag !== '') {
            return filter_var($flag, FILTER_VALIDATE_BOOLEAN);
        }
        $dir = $this->modelsDir();
        $base = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, base_path()), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        return $dir !== null && str_starts_with(strtolower($dir), strtolower($base));
    }

    /** ¿Es una opción válida de config('audio.guitar_modes')? */
    public static function isMode(?string $mode): bool
    {
        return $mode !== null && array_key_exists($mode, config('audio.guitar_modes'));
    }

    /** Devuelve null si todo está listo o un mensaje explicando qué falta. */
    public function problem(): ?string
    {
        $python = $this->python();
        if (! $python || ! is_file($python)) {
            return 'No se encuentra el Python del separador para dividir la guitarra. Revisa SEPARATOR_BIN o GUITARS_PYTHON en el .env.';
        }
        $script = $this->script();
        if (! $script || ! is_file($script)) {
            return 'No se encuentra tools/separador/guitarras.py. Revisa GUITARS_SCRIPT en el .env.';
        }
        $dir = $this->modelsDir();
        if ($dir && ! is_dir($dir) && $this->canDownload()) {
            @mkdir($dir, 0775, true);
        }
        if (! $dir || ! is_dir($dir)) {
            return 'No se encuentra la carpeta de modelos de guitarra. Revisa GUITARS_MODELS_DIR en el .env.';
        }

        return null;
    }

    /**
     * Prepara el proceso. Las rutas las construye la aplicación y se pasan como
     * lista de argumentos (sin shell).
     *
     * @param  string|null  $guitarFile  pista de guitarra de htdemucs_6s; si falta, se usa el modelo de becruily
     */
    public function process(string $inputFile, string $outputDir, string $mode, ?string $guitarFile, int $timeout): Process
    {
        $norm = fn (string $p) => str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $p);

        $args = [
            $this->python(), $this->script(), $norm($inputFile),
            '--salida', $norm($outputDir),
            '--modelos', $this->modelsDir(),
            // Siempre WAV de 24 bits en la carpeta de trabajo (sin recortes: guitarras.py
            // baja el volumen si haría falta); el formato final lo pone StemEncoder.
            '--formato', 'WAV', '--pcm24',
            '--solapes', (string) max(1, (int) config('audio.guitars.overlap', 4)),
        ];
        // becruily: guitarras desde la mezcla. htdemucs y paneo: la pista que ya hay
        // (si el modelo elegido no la generó, también se usa becruily).
        if ($mode !== 'becruily' && $guitarFile) {
            array_push($args, '--guitarra', 'htdemucs', '--pista-guitarra', $norm($guitarFile));
        } else {
            array_push($args, '--guitarra', 'becruily');
        }
        array_push($args, '--modo', $mode === 'paneo' ? 'paneo' : 'modelo');
        if (! $this->canDownload()) {
            $args[] = '--sin-descargar';
        }

        return new Process($args, $norm($outputDir), [
            'PYTHONUNBUFFERED' => '1',
            'PYTHONIOENCODING' => 'utf-8',
        ], null, $timeout);
    }
}
