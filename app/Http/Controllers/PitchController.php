<?php

namespace App\Http\Controllers;

use App\Jobs\TransposeSong;
use App\Models\Song;
use App\Services\PitchEngine;
use App\Services\QueueWatchdog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Afinación (A4 de referencia) y cambio de tono de una canción, desde el mezclador. */
class PitchController extends Controller
{
    public function __construct(private PitchEngine $engine) {}

    public function show(Song $song): JsonResponse
    {
        $this->authorize('view', $song);

        return $this->state($song);
    }

    /** Mide la afinación (en segundo plano). */
    public function detect(Song $song): JsonResponse
    {
        $this->authorize('update', $song);
        if ($error = $this->cannotStart($song)) {
            return response()->json(['message' => $error], 422);
        }
        TransposeSong::enqueue($song, TransposeSong::ACTION_DETECT);

        return $this->state($song->fresh());
    }

    /**
     * Cambia el tono: semitonos (−12 a +12), corrección a 440 y qué pistas se
     * transponen. Si esa versión ya está en la caché, se usa al instante;
     * 0 semitonos sin corrección = volver al tono original.
     */
    public function apply(Request $request, Song $song): JsonResponse
    {
        $this->authorize('update', $song);
        $max = (int) config('audio.pitch.max_semitones', 12);
        $data = $request->validate([
            'semitones' => ['required', 'integer', "between:-{$max},{$max}"],
            'fix' => ['required', 'boolean'],
            'stems' => ['present', 'array'],
            'stems.*' => ['string', Rule::in($this->engine->stems($song))],
        ], [
            'semitones.between' => "El cambio de tono debe estar entre −{$max} y +{$max} semitonos.",
            'stems.*.in' => 'Esa pista no es de esta canción.',
        ]);
        $semitones = (int) $data['semitones'];
        $fix = (bool) $data['fix'];
        $stems = array_values(array_unique($data['stems']));

        if ($song->pitchBusy()) {
            return response()->json(['message' => 'Ya hay un cambio de tono en marcha. Espera a que termine o cancélalo.'], 422);
        }

        // Volver al original: no hay nada que procesar.
        if ($semitones === 0 && ! $fix) {
            $song->update([
                'pitch_semitones' => 0, 'pitch_fix' => false, 'pitch_stems' => $stems,
                'pitch_version' => null, 'pitch_status' => null, 'pitch_error' => null, 'pitch_verify_cents' => null,
            ]);

            return $this->state($song->fresh());
        }
        if ($stems === []) {
            return response()->json(['message' => 'Elige al menos una pista para transponer.'], 422);
        }
        if ($error = $this->cannotStart($song)) {
            return response()->json(['message' => $error], 422);
        }

        // Ya calculada (y con la afinación conocida si hay que corregir): al instante.
        if (! $fix || $song->tuning_cents !== null) {
            $version = $this->engine->versionName($song, $semitones, $fix, $stems);
            if ($this->engine->isCached($song, $version)) {
                $song->update([
                    'pitch_semitones' => $semitones, 'pitch_fix' => $fix, 'pitch_stems' => $stems,
                    'pitch_version' => $version, 'pitch_status' => Song::STATUS_READY, 'pitch_error' => null,
                ]);
                @touch(Storage::disk('audio')->path(PitchEngine::versionDir($song, $version)));

                return $this->state($song->fresh());
            }
        }

        TransposeSong::enqueue($song, TransposeSong::ACTION_TRANSPOSE, $semitones, $fix, $stems);

        return $this->state($song->fresh());
    }

    public function cancel(Song $song): JsonResponse
    {
        $this->authorize('update', $song);
        if (! $song->pitchBusy()) {
            return response()->json(['message' => 'No hay ningún cambio de tono en marcha.'], 422);
        }
        // El trabajo ve el cambio de estado, detiene el proceso y limpia.
        QueueWatchdog::forgetJobs(TransposeSong::class, $song->id);
        $song->update(['pitch_status' => Song::STATUS_CANCELED, 'pitch_error' => null]);

        return $this->state($song->fresh());
    }

    /**
     * ZIP con la mezcla y cada pista de la versión que suena, en WAV de 24 bits:
     * "Mi_cancion_+2st_440.wav", "Mi_cancion_+2st_440_vocals.wav"...
     */
    public function download(Song $song): BinaryFileResponse|JsonResponse
    {
        $this->authorize('view', $song);
        $version = $song->pitch_version;
        if ($version === null || ! $this->engine->isCached($song, $version)) {
            return response()->json(['message' => 'Primero aplica un cambio de tono o la corrección a 440.'], 422);
        }
        if ($error = $this->engine->problem()) {
            return response()->json(['message' => $error], 422);
        }

        $disk = Storage::disk('audio');
        $name = self::fileBase($song->title).'_'.PitchEngine::label($version);
        $zip = $song->directory().'/tono/descarga_'.Str::random(8).'.zip';
        $process = $this->engine->exportProcess($disk->path(PitchEngine::versionDir($song, $version)), $disk->path($zip), $name, 600);
        $process->run();
        if (! $process->isSuccessful() || ! $disk->exists($zip)) {
            $disk->delete($zip);

            return response()->json(['message' => 'No se pudo preparar la descarga. '.Str::limit(trim($process->getErrorOutput()), 300)], 500);
        }

        return response()->download($disk->path($zip), $name.'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /** Nombre de archivo seguro a partir del título (solo letras, números, - y _). */
    public static function fileBase(string $title): string
    {
        $base = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', Str::ascii($title)), '_');

        return Str::limit($base !== '' ? $base : 'cancion', 60, '');
    }

    private function cannotStart(Song $song): ?string
    {
        return match (true) {
            $song->pitchBusy() => 'Ya hay un cambio de tono en marcha.',
            $song->isSeparating() => 'Espera a que termine la separación en pistas.',
            ! $song->hasAudio() => 'Esa canción todavía no tiene audio.',
            default => $this->engine->problem(),
        };
    }

    private function state(Song $song): JsonResponse
    {
        return response()->json([
            'pitch' => $song->pitchState(),
            'urls' => MixerController::trackUrls($song),
        ]);
    }
}
