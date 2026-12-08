<?php

namespace App\Policies;

use App\Models\User;
use App\Models\YoutubeImport;

/** Cada usuario solo ve y controla sus propias importaciones de YouTube. */
class YoutubeImportPolicy
{
    public function update(User $user, YoutubeImport $import): bool
    {
        return $import->user_id === $user->id;
    }
}
