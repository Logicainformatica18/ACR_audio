<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Región programada de una pista:
 * - silence: la pista no suena entre start_seconds y end_seconds;
 * - zone (zona activa): la pista SOLO suena dentro de sus zonas.
 * Si un silencio cae dentro de una zona, gana el silencio.
 */
class ScheduledSilence extends Model
{
    public const KIND_SILENCE = 'silence';

    public const KIND_ZONE = 'zone';

    public const KINDS = [self::KIND_SILENCE, self::KIND_ZONE];

    protected $fillable = [
        'kind',
        'start_seconds',
        'end_seconds',
    ];

    protected function casts(): array
    {
        return [
            'start_seconds' => 'float',
            'end_seconds' => 'float',
        ];
    }

    public function track(): BelongsTo
    {
        return $this->belongsTo(Track::class);
    }
}
