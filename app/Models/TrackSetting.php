<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ajustes de una pista en el mezclador.
 */
class TrackSetting extends Model
{
    /**
     * Volumen máximo de una pista: +12 dB (10^(12/20) ≈ 3,981). Hasta 1 es el
     * volumen normal; por encima, el mezclador aplica un limitador en la salida.
     * Mismo valor que MAX_VOLUME en resources/js/lib/mixer/limiter.ts.
     */
    public const MAX_VOLUME = 3.982;

    protected $fillable = [
        'volume',
        'muted',
        'solo',
        'region_mode',
        'zones_off',
    ];

    protected function casts(): array
    {
        return [
            'volume' => 'float',
            'muted' => 'boolean',
            'solo' => 'boolean',
            'zones_off' => 'boolean',
        ];
    }

    public function track(): BelongsTo
    {
        return $this->belongsTo(Track::class);
    }
}
