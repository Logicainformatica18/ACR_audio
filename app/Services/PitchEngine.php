<?php

namespace App\Services;

use App\Models\Song;
use App\Models\Track;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Envoltorio de tools/afinacion/afinacion.py (detección de la afinación y
 * transposición de todas las pistas). El script escribe una línea JSON por evento:
 *   {"tipo":"progreso","pct":35}  {"tipo":"latido"}
 *   {"tipo":"afinacion","cents":12.3,"hz":443.1,"confianza":0.8,...}
 *   {"tipo":"verificacion","cents":0.8,"ok":true}
 *   {"tipo":"fin"}  /  {"tipo":"error","mensaje":"..."}
 *
 * Las versiones transpuestas se guardan en {usuario}/{canción}/tono/{versión}/,
 * con un nombre como "+2st_440_1a2b3c4d": semitonos, corrección a 440 y una
 * huella de las pistas elegidas, la afinación y los archivos de origen (si se
 * vuelve a separar la canción, la huella cambia y no se usa una versión vieja).
 */
class PitchEngine
{
    /** Pistas que por defecto no se transponen (suenan artificiales). */
    public const NOT_SHIFTED = ['drums'];

    public const VERSION_PATTERN = '/^[+-]?\d{1,2}st(_440)?_[a-f0-9]{8}$/';

    public function python(): ?string
    {
        return ChordEngine::resolve(config('audio.pitch.python') ?: config('audio.chords.python'));
    }

    public function script(): ?string
    {
        return ChordEngine::resolve(config('audio.pitch.script'));
    }

    public function rubberband(): ?string
    {
        $bin = ChordEngine::resolve(config('audio.pitch.rubberband'));

        return $bin && is_file($bin) ? $bin : null;
    }

    /** null si todo está listo, o un mensaje explicando qué falta. */
    public function problem(): ?string
    {
        if (! $this->python() || ! is_file($this->python())) {
            return 'No se encuentra el Python del motor de acordes (lo usa también el cambio de tono). Ejecuta instalar.bat o revisa CHORDS_PYTHON / PITCH_PYTHON en el .env.';
        }
        if (! $this->script() || ! is_file($this->script())) {
            return 'No se encuentra tools\\afinacion\\afinacion.py. Revisa PITCH_SCRIPT en el .env.';
        }

        return null;
    }

    /**
     * Pistas de la canción: las separadas (sin el original) o, si no está
     * separada, solo el original.
     *
     * @return array<string, string> pista => ruta absoluta
     */
    public function inputs(Song $song): array
    {
        $disk = Storage::disk('audio');
        $files = [];
        $tracks = $song->tracks()->get();
        foreach ($tracks as $track) {
            if ($track->isOriginal() === $song->isSeparated()) {
                continue; // separada: sin el original; sin separar: solo el original
            }
            if ($disk->exists($track->path())) {
                $files[$track->stem] = self::native($disk->path($track->path()));
            }
        }

        return $files;
    }

    /** Pistas que se pueden transponer (todas las de inputs). @return array<int, string> */
    public function stems(Song $song): array
    {
        $stems = $song->tracks()->pluck('stem')->all();

        return array_values(array_filter($stems, fn ($s) => $song->isSeparated() ? $s !== Track::ORIGINAL : $s === Track::ORIGINAL));
    }

    /** Pistas que se transponen por defecto: todas menos la batería. @return array<int, string> */
    public function defaultStems(Song $song): array
    {
        return array_values(array_diff($this->stems($song), self::NOT_SHIFTED));
    }

    /**
     * Nombre de la versión (carpeta de la caché) para estos ajustes.
     *
     * @param  array<int, string>  $stems
     */
    public function versionName(Song $song, int $semitones, bool $fix, array $stems): string
    {
        sort($stems);
        $sources = $song->tracks()->get()
            ->map(fn (Track $t) => $t->stem.':'.$t->file_name.':'.$t->size)
            ->sort()->implode('|');
        $hash = substr(md5(implode(',', $stems).'#'.($fix ? (string) $song->tuning_cents : '').'#'.$sources), 0, 8);

        return ($semitones === 0 ? '0' : sprintf('%+d', $semitones)).'st'.($fix ? '_440' : '').'_'.$hash;
    }

    /** Nombre legible para descargar: "+2st_440" (sin la huella). */
    public static function label(string $version): string
    {
        return preg_replace('/_[a-f0-9]{8}$/', '', $version);
    }

    /** Semitonos de una versión ("+2st_440_…" -> 2). */
    public static function semitonesOf(?string $version): int
    {
        return $version !== null && preg_match('/^([+-]?\d{1,2})st/', $version, $m) ? (int) $m[1] : 0;
    }

    public static function versionDir(Song $song, string $version): string
    {
        return $song->directory().'/tono/'.$version;
    }

    /** ¿Están ya todas las pistas de esa versión en la caché? */
    public function isCached(Song $song, string $version): bool
    {
        $disk = Storage::disk('audio');
        $dir = self::versionDir($song, $version);
        foreach (array_keys($this->inputs($song)) as $stem) {
            if (! $disk->exists("{$dir}/{$stem}.flac")) {
                return false;
            }
        }

        return $disk->exists("{$dir}/mezcla.flac");
    }

    /** Ruta (en el disco "audio") de una pista transpuesta, o null si no existe. */
    public static function trackFile(Song $song, Track $track, ?string $version): ?string
    {
        if ($version === null || ! preg_match(self::VERSION_PATTERN, $version)) {
            return null;
        }
        $path = self::versionDir($song, $version).'/'.$track->stem.'.flac';

        return Storage::disk('audio')->exists($path) ? $path : null;
    }

    /** Deja como mucho N versiones en la caché (siempre la actual y la que se está usando). */
    public function prune(Song $song, array $keep): void
    {
        $disk = Storage::disk('audio');
        $dirs = collect($disk->directories($song->directory().'/tono'))
            ->reject(fn ($d) => in_array(basename($d), $keep, true))
            ->sortByDesc(fn ($d) => @filemtime($disk->path($d)) ?: 0)
            ->values();
        $max = max(0, (int) config('audio.pitch.cache_versions', 3) - count(array_filter($keep)));
        foreach ($dirs->slice($max) as $dir) {
            $disk->deleteDirectory($dir);
        }
    }

    /** @param  array<string, string>  $files */
    public function detectProcess(array $files, int $timeout): Process
    {
        return $this->process(['detectar', ...self::pairs($files)], $timeout);
    }

    /**
     * @param  array<string, string>  $files
     * @param  array<int, string>  $stems
     */
    public function transposeProcess(array $files, string $outDir, int $semitones, bool $fix, ?float $cents, array $stems, int $timeout): Process
    {
        return $this->process([
            'transponer', ...self::pairs($files),
            '--salida', self::native($outDir),
            '--semitonos', (string) $semitones,
            '--cents', (string) ($cents ?? 0),
            ...($fix ? ['--corregir'] : []),
            '--mover', implode(',', $stems),
        ], $timeout);
    }

    public function exportProcess(string $inDir, string $zip, string $name, int $timeout): Process
    {
        return $this->process(['exportar', '--entrada', self::native($inDir), '--zip', self::native($zip), '--nombre', $name], $timeout);
    }

    /**
     * Las rutas y nombres los construye la aplicación (ids y nombres fijos) y
     * se pasan como lista de argumentos, sin shell.
     *
     * @param  array<int, string>  $args
     */
    private function process(array $args, int $timeout): Process
    {
        $env = ['PYTHONUNBUFFERED' => '1', 'PYTHONIOENCODING' => 'utf-8'];
        if ($rb = $this->rubberband()) {
            $env['RUBBERBAND_BIN'] = $rb;
        }

        return new Process([$this->python(), $this->script(), ...$args], dirname($this->script()), $env, null, $timeout);
    }

    /** @param  array<string, string>  $files @return array<int, string> */
    private static function pairs(array $files): array
    {
        return array_map(fn ($stem, $path) => $stem.'='.$path, array_keys($files), array_values($files));
    }

    private static function native(string $path): string
    {
        return str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    }
}
