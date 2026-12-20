<?php

namespace Tests\Feature;

use App\Models\Song;
use App\Models\Track;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Corte del final: la canción entera (todas las pistas) termina en end_cut
 * con un fundido de salida. Es de la canción: no se guarda por pista.
 */
class EndCutTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Song $song;

    private Track $vocals;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('audio');
        $this->owner = User::factory()->create();
        $this->song = Song::factory()->for($this->owner)->ready()->create(['duration' => 300]);
        $this->vocals = $this->song->tracks()->create(['stem' => 'vocals', 'file_name' => 'vocals.flac', 'size' => 100, 'position' => 0]);
    }

    private function save(?array $end)
    {
        return $this->actingAs($this->owner)->putJson("/songs/{$this->song->id}/mixer", [
            'tracks' => [['id' => $this->vocals->id, 'volume' => 1, 'muted' => false, 'solo' => false]],
            'silences' => [],
        ] + ($end === null ? [] : ['end' => $end]));
    }

    public function test_the_cut_is_saved_and_comes_back_in_the_mixer_and_for_continuous_playback(): void
    {
        $this->save(['at' => 210.5, 'fade' => 6])->assertOk();
        $this->assertSame(210.5, $this->song->fresh()->end_cut);
        $this->assertSame(6.0, $this->song->fresh()->end_fade);

        $this->actingAs($this->owner)->get("/songs/{$this->song->id}")
            ->assertInertia(fn (Assert $page) => $page->where('end.at', 210.5)->where('end.fade', 6)->etc());
        $this->actingAs($this->owner)->getJson("/songs/{$this->song->id}/mixer/data")
            ->assertJsonPath('end.at', 210.5);
    }

    public function test_removing_the_cut_and_saving_without_it_keeps_the_rest(): void
    {
        $this->save(['at' => 100, 'fade' => 4])->assertOk();
        $this->save(null)->assertOk(); // un guardado sin «end» no lo toca
        $this->assertSame(100.0, $this->song->fresh()->end_cut);

        $this->save(['at' => null, 'fade' => 4])->assertOk();
        $this->assertNull($this->song->fresh()->end_cut);
    }

    public function test_songs_without_cut_play_complete_with_a_default_fade(): void
    {
        $this->actingAs($this->owner)->get("/songs/{$this->song->id}")
            ->assertInertia(fn (Assert $page) => $page->where('end.at', null)->where('end.fade', 4)->etc());
    }

    public function test_invalid_cuts_are_rejected(): void
    {
        $this->save(['at' => 0.2, 'fade' => 4])->assertUnprocessable()->assertJsonValidationErrors('end.at');
        $this->save(['at' => 9999, 'fade' => 4])->assertUnprocessable()->assertJsonValidationErrors('end.at');
        $this->save(['at' => 100, 'fade' => 60])->assertUnprocessable()->assertJsonValidationErrors('end.fade');
    }

    public function test_saved_mixes_keep_the_cut(): void
    {
        $settings = [
            'master' => 1,
            'tracks' => [['id' => $this->vocals->id, 'volume' => 1, 'muted' => false, 'solo' => false]],
            'silences' => [],
            'show_original' => false,
            'range' => null,
            'end' => ['at' => 180, 'fade' => 8],
        ];
        $mix = $this->actingAs($this->owner)->postJson("/songs/{$this->song->id}/mixes", ['name' => 'Corta', 'settings' => $settings])
            ->assertCreated()->json('mix');
        $this->assertEquals(['at' => 180, 'fade' => 8], $mix['settings']['end']);
    }

    public function test_other_users_cannot_change_the_cut(): void
    {
        $this->actingAs(User::factory()->create())->putJson("/songs/{$this->song->id}/mixer", [
            'tracks' => [], 'silences' => [], 'end' => ['at' => 50, 'fade' => 4],
        ])->assertForbidden();
        $this->assertNull($this->song->fresh()->end_cut);
    }
}
