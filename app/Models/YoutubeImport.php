<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un lote de videos de YouTube importados juntos (normalmente una lista).
 * El avance se calcula con las canciones del lote: terminadas = lista,
 * con error o canceladas; pendientes = en cola, descargando o en pausa.
 */
class YoutubeImport extends Model
{
    protected $fillable = ['playlist_id', 'title', 'paused_at', 'dismissed_at'];

    protected function casts(): array
    {
        return ['paused_at' => 'datetime', 'dismissed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function songs(): HasMany
    {
        return $this->hasMany(Song::class);
    }

    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }

    public function isPaused(): bool
    {
        return $this->paused_at !== null;
    }

    /** Lo que ve la lista de canciones (el avance lo cuenta la interfaz con las canciones). */
    public function toPanel(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'paused' => $this->isPaused(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
