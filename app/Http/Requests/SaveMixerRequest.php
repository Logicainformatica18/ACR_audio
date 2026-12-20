<?php

namespace App\Http\Requests;

use App\Models\ScheduledSilence;
use App\Models\Song;
use App\Models\TrackSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Estado completo del mezclador que envía el guardado automático:
 * volumen general, ajustes de cada pista y silencios programados.
 */
class SaveMixerRequest extends FormRequest
{
    public const MAX_SILENCES = 500;

    /** Fundido de salida más largo para el corte del final (s). */
    public const MAX_END_FADE = 20;

    public function authorize(): bool
    {
        /** @var Song $song */
        $song = $this->route('song');

        return $this->user()?->can('update', $song) ?? false;
    }

    public function rules(): array
    {
        /** @var Song $song */
        $song = $this->route('song');
        $trackIds = $song->tracks()->pluck('id')->all();
        // Margen de 1 s sobre la duración por redondeos del navegador.
        $maxTime = $song->duration ? $song->duration + 1 : 86400;

        return [
            'master_volume' => ['sometimes', 'numeric', 'between:0,1'],
            'tracks' => ['present', 'array', 'max:'.max(1, count($trackIds))],
            'tracks.*.id' => ['required', 'integer', 'distinct', Rule::in($trackIds)],
            'tracks.*.volume' => ['required', 'numeric', 'between:0,'.TrackSetting::MAX_VOLUME],
            'tracks.*.muted' => ['required', 'boolean'],
            'tracks.*.solo' => ['required', 'boolean'],
            'tracks.*.mode' => ['sometimes', Rule::in(ScheduledSilence::KINDS)],
            'tracks.*.zones_off' => ['sometimes', 'boolean'],
            'silences' => ['present', 'array', 'max:'.self::MAX_SILENCES],
            'silences.*.track_id' => ['required', 'integer', Rule::in($trackIds)],
            'silences.*.start' => ['required', 'numeric', 'min:0', "max:{$maxTime}"],
            'silences.*.end' => ['required', 'numeric', 'min:0', "max:{$maxTime}"],
            'silences.*.kind' => ['sometimes', Rule::in(ScheduledSilence::KINDS)],
            // Corte del final (toda la canción): null = suena completa.
            'end' => ['sometimes', 'array'],
            'end.at' => ['present_with:end', 'nullable', 'numeric', 'min:1', "max:{$maxTime}"],
            'end.fade' => ['required_with:end', 'numeric', 'between:0,'.self::MAX_END_FADE],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                foreach ((array) $this->input('silences', []) as $i => $s) {
                    if (is_numeric($s['start'] ?? null) && is_numeric($s['end'] ?? null) && $s['end'] - $s['start'] < 0.05) {
                        $what = ($s['kind'] ?? null) === ScheduledSilence::KIND_ZONE ? 'una zona activa' : 'un silencio';
                        $validator->errors()->add("silences.{$i}.end", "El final de {$what} debe ser posterior al inicio.");
                    }
                }
            },
        ];
    }
}
