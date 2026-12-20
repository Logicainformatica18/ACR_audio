<?php

namespace App\Http\Controllers;

use App\Jobs\DetectTuning;
use App\Models\Song;
use App\Services\QueueWatchdog;
use App\Services\TuningDetector;
use Illuminate\Http\JsonResponse;

/**
 * Afinación de referencia (A4) de una canción, desde el mezclador. El cambio
 * de tono es del navegador (tiempo real) y no se guarda: aquí solo se mide.
 */
class TuningController extends Controller
{
    public function show(Song $song): JsonResponse
    {
        $this->authorize('view', $song);

        return response()->json(['tuning' => $song->tuningState()]);
    }

    public function detect(Song $song, TuningDetector $detector): JsonResponse
    {
        $this->authorize('update', $song);
        $error = match (true) {
            $song->tuningBusy() => 'Ya se está midiendo la afinación.',
            $song->isSeparating() => 'Espera a que termine la separación en pistas.',
            ! $song->hasAudio() => 'Esa canción todavía no tiene audio.',
            default => $detector->problem(),
        };
        if ($error) {
            return response()->json(['message' => $error], 422);
        }
        DetectTuning::enqueue($song);

        return response()->json(['tuning' => $song->fresh()->tuningState()]);
    }

    public function cancel(Song $song): JsonResponse
    {
        $this->authorize('update', $song);
        if (! $song->tuningBusy()) {
            return response()->json(['message' => 'No se está midiendo la afinación.'], 422);
        }
        // El trabajo ve el cambio de estado y detiene el proceso.
        QueueWatchdog::forgetJobs(DetectTuning::class, $song->id);
        $song->update(['tuning_status' => Song::STATUS_CANCELED, 'tuning_error' => null]);

        return response()->json(['tuning' => $song->fresh()->tuningState()]);
    }
}
