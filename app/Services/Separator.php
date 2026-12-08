<?php

namespace App\Services;

use Symfony\Component\Process\Process;

/**
 * Envoltorio de audio-separator.exe.
 *
 * Por defecto es el del proyecto (tools/separador), pero SEPARATOR_BIN y
 * SEPARATOR_MODELS_DIR pueden apuntar a un separador instalado fuera.
 * Los modelos se descargan solos la primera vez solo si la carpeta de modelos
 * está dentro del proyecto (o SEPARATOR_AUTO_DOWNLOAD=true): una carpeta
 * externa nunca se modifica.
 */
class Separator
{
    /** Nombres de pista que produce audio-separator -> nombre interno. */
    public const STEM_NAMES = [
        'Vocals' => 'vocals',
        'Drums' => 'drums',
        'Bass' => 'bass',
        'Guitar' => 'guitar',
        'Piano' => 'piano',
        'Other' => 'other',
        'Instrumental' => 'instrumental',
    ];

    public function binary(): ?string
    {
        return ChordEngine::resolve(config('audio.separator.bin'));
    }

    public function modelsDir(): ?string
    {
        return ChordEngine::resolve(config('audio.separator.models_dir'));
    }

    /** ¿Se puede descargar un modelo que falta en la carpeta de modelos? */
    public function canDownload(): bool
    {
        $flag = config('audio.separator.auto_download');
        if ($flag !== null && $flag !== '') {
            return filter_var($flag, FILTER_VALIDATE_BOOLEAN);
        }
        $dir = $this->modelsDir();
        $base = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, base_path()), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        return $dir !== null && str_starts_with(strtolower($dir), strtolower($base));
    }

    public function isDownloaded(string $model): bool
    {
        $dir = $this->modelsDir();

        return $dir !== null && is_file($dir.DIRECTORY_SEPARATOR.$model);
    }

    /**
     * Modelos que se pueden usar: los ya descargados y, si se permite descargar,
     * también los demás de config/audio.php.
     *
     * @return array<string, string> archivo => descripción
     */
    public function availableModels(): array
    {
        $models = [];
        foreach (config('audio.models') as $file => $label) {
            if ($this->isDownloaded($file)) {
                $models[$file] = $label;
            } elseif ($this->canDownload()) {
                $models[$file] = $label.' · se descarga la primera vez';
            }
        }

        return $models;
    }

    /** Devuelve null si todo está listo o un mensaje explicando qué falta. */
    public function problemWith(string $model): ?string
    {
        if (! $this->binary() || ! is_file($this->binary())) {
            return 'No se encuentra audio-separator. Ejecuta instalar.bat o revisa SEPARATOR_BIN en el .env.';
        }
        $dir = $this->modelsDir();
        if ($dir && ! is_dir($dir) && $this->canDownload()) {
            @mkdir($dir, 0775, true);
        }
        if (! $dir || ! is_dir($dir)) {
            return 'No se encuentra la carpeta de modelos. Revisa SEPARATOR_MODELS_DIR en el .env.';
        }
        if (! array_key_exists($model, $this->availableModels())) {
            return "El modelo {$model} no está descargado en la carpeta de modelos.";
        }

        return null;
    }

    /**
     * Prepara el proceso. Todas las rutas las construye la aplicación: ninguna
     * contiene texto escrito por el usuario. Se pasan como lista de argumentos
     * (sin shell), así que no hay riesgo de inyección de comandos.
     */
    public function process(string $inputFile, string $outputDir, string $model, int $timeout): Process
    {
        $customNames = json_encode(array_combine(
            array_keys(self::STEM_NAMES),
            array_values(self::STEM_NAMES),
        ));

        // Rutas con un único tipo de separador (Storage mezcla / y \ en Windows).
        $inputFile = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $inputFile);
        $outputDir = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $outputDir);

        $process = new Process([
            $this->binary(),
            $inputFile,
            '-m', $model,
            '--model_file_dir', $this->modelsDir(),
            '--output_dir', $outputDir,
            // Siempre WAV en la carpeta de trabajo: el formato final lo pone StemEncoder.
            '--output_format', 'WAV',
            '--custom_output_names', $customNames,
        ], $outputDir, [
            // Salida de Python sin búfer y en UTF-8, para leer el log en vivo.
            'PYTHONUNBUFFERED' => '1',
            'PYTHONIOENCODING' => 'utf-8',
        ], null, $timeout);

        return $process;
    }

    /**
     * Identifica la pista de un archivo de salida: "vocals.flac" o
     * "original_(Vocals)_htdemucs_6s.flac" -> "vocals". null si no se reconoce.
     */
    public static function stemFromFileName(string $fileName): ?string
    {
        $base = strtolower(pathinfo($fileName, PATHINFO_FILENAME));
        $known = array_values(self::STEM_NAMES);

        if (in_array($base, $known, true)) {
            return $base;
        }
        if (preg_match_all('/\(([^)]+)\)/', $base, $m)) {
            foreach ($m[1] as $candidate) {
                if (in_array(trim($candidate), $known, true)) {
                    return trim($candidate);
                }
            }
        }

        return null;
    }

    /** Último porcentaje de progreso que aparece en la salida (barras de tqdm). */
    public static function progressFromOutput(string $output): ?int
    {
        if (preg_match_all('/(\d{1,3})%\|/', $output, $m)) {
            return min(100, (int) end($m[1]));
        }

        return null;
    }

    /** Duración en segundos con ffprobe (null si no se puede). */
    public static function probeDuration(string $file): ?float
    {
        $probe = new Process(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $file]);
        $probe->setTimeout(60);

        try {
            $probe->run();
        } catch (\Throwable) {
            return null;
        }

        $value = trim($probe->getOutput());

        return $probe->isSuccessful() && is_numeric($value) ? round((float) $value, 3) : null;
    }
}
