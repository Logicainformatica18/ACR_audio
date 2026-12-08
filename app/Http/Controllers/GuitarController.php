<?php

namespace App\Http\Controllers;

use App\Jobs\SplitGuitars;
use App\Models\Song;
use App\Services\QueueWatchdog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Guitarra solista / rítmica de una canción ya separada (desde el mezclador). */
class GuitarController extends Controller
{
    public function show(Song $song): JsonResponse
    {
        $this->authorize('view', $song);

        return response()->json(['guitar' => $song->guitarState()]);
    }

    public function store(Request $request, Song $song): JsonResponse
    {
        $this->authorize('update', $song);
        $data = $request->validate([
            'mode' => ['nullable', Rule::in(array_keys(config('audio.guitar_modes')))],
        ]);

        if (! $song->canSplitGuitars()) {
            return response()->json(['message' => match (true) {
                $song->guitarsBusy() => 'La guitarra ya se está dividiendo.',
                ! $song->isSeparated() => 'Primero separa la canción en pistas.',
                default => 'Esta canción no tiene una pista de guitarra entera para dividir.',
            }], 422);
        }

        $mode = $data['mode'] ?? $request->user()->preferences()->effectiveGuitarSplit() ?? 'becruily';
        SplitGuitars::enqueue($song, $mode);

        return response()->json(['guitar' => $song->fresh()->guitarState()]);
    }

    public function cancel(Song $song): JsonResponse
    {
        $this->authorize('update', $song);
        if (! $song->guitarsBusy()) {
            return response()->json(['message' => 'No hay ninguna división de guitarra en marcha.'], 422);
        }

        // El trabajo ve el cambio de estado, detiene el proceso y limpia.
        QueueWatchdog::forgetJobs(SplitGuitars::class, $song->id);
        $song->update(['guitar_status' => Song::STATUS_CANCELED, 'guitar_error' => null]);

        return response()->json(['guitar' => $song->fresh()->guitarState()]);
    }

    /** Opciones para elegir en el mezclador (las de config/audio.php). */
    public static function modes(): array
    {
        return collect(config('audio.guitar_modes'))
            ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])
            ->values()
            ->all();
    }
}
