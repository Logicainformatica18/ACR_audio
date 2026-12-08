<?php

namespace Tests\Feature;

use App\Models\Folder;
use App\Models\Song;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Reproducción continua: la lista de la carpeta en el mezclador y los datos para precargar la siguiente. */
class ContinuousPlaybackTest extends TestCase
{
    use RefreshDatabase;

    private function songIn(User $user, ?Folder $folder, string $title, array $extra = []): Song
    {
        $song = Song::factory()->for($user)->ready()->create(['folder_id' => $folder?->id, 'title' => $title, ...$extra]);
        $track = $song->tracks()->create(['stem' => 'guitar_lead', 'file_name' => 'guitar_lead.flac', 'size' => 10, 'position' => 1]);
        $track->setting()->updateOrCreate([], ['volume' => 0.4, 'muted' => true, 'solo' => false]);
        $track->silences()->create(['start_seconds' => 1, 'end_seconds' => 2]);

        return $song;
    }

    public function test_the_mixer_gets_the_songs_of_the_same_folder_in_list_order(): void
    {
        $user = User::factory()->create();
        $user->preferences()->update(['songs_sort' => 'title']);
        $folder = $user->folders()->create(['name' => 'Ensayo', 'position' => 0]);
        $b = $this->songIn($user, $folder, 'B canción');
        $a = $this->songIn($user, $folder, 'A canción');
        $this->songIn($user, $folder, 'C bajando', ['download_status' => Song::STATUS_PROCESSING]); // aún sin audio
        $this->songIn($user, null, 'Otra carpeta');
        $this->songIn(User::factory()->create(), $folder, 'De otro usuario');

        $this->actingAs($user)->get("/songs/{$b->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->has('playlist', 2)
            ->where('playlist.0.id', $a->id)
            ->where('playlist.1.id', $b->id)
            ->where('playlist.0.separated', true));

        // Sin carpeta: las demás sin carpeta.
        $loose = Song::where('title', 'Otra carpeta')->first();
        $this->actingAs($user)->get("/songs/{$loose->id}")->assertInertia(fn ($page) => $page->has('playlist', 1)->where('playlist.0.id', $loose->id));
    }

    public function test_preload_data_brings_each_song_with_its_own_saved_mix(): void
    {
        $user = User::factory()->create();
        $song = $this->songIn($user, null, 'Con su mezcla');

        $this->actingAs($user)->getJson("/songs/{$song->id}/mixer/data")->assertOk()
            ->assertJsonPath('song.title', 'Con su mezcla')
            ->assertJsonPath('tracks.0.stem', 'guitar_lead')
            ->assertJsonPath('tracks.0.muted', true)
            ->assertJsonPath('tracks.0.volume', 0.4)
            ->assertJsonPath('tracks.0.silences.0.start', 1);

        // Solo el dueño; y no si aún no tiene audio.
        $this->actingAs(User::factory()->create())->getJson("/songs/{$song->id}/mixer/data")->assertForbidden();
        $downloading = Song::factory()->for($user)->create(['download_status' => Song::STATUS_PROCESSING, 'youtube_id' => 'aaaaaaaaaa1']);
        $this->actingAs($user)->getJson("/songs/{$downloading->id}/mixer/data")->assertUnprocessable();
    }
}
