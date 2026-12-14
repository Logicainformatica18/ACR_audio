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
 * Zonas activas: tramos donde la pista SÍ suena. Se guardan con los silencios
 * (con su tipo), y cada pista recuerda su modo y si las zonas están apagadas.
 */
class ActiveZonesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Song $song;

    private Track $lead;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('audio');
        $this->owner = User::factory()->create();
        $this->song = Song::factory()->for($this->owner)->ready()->create(['duration' => 200]);
        $this->lead = $this->song->tracks()->create(['stem' => 'guitar_lead', 'file_name' => 'guitar_lead.flac', 'size' => 100, 'position' => 0]);
    }

    private function save(array $track, array $silences)
    {
        return $this->actingAs($this->owner)->putJson("/songs/{$this->song->id}/mixer", [
            'tracks' => [['id' => $this->lead->id, 'volume' => 1, 'muted' => false, 'solo' => false] + $track],
            'silences' => $silences,
        ]);
    }

    public function test_zones_mode_and_switch_are_saved_and_come_back_in_the_mixer(): void
    {
        $this->save(['mode' => 'zone', 'zones_off' => true], [
            ['track_id' => $this->lead->id, 'kind' => 'zone', 'start' => 60, 'end' => 90],
            ['track_id' => $this->lead->id, 'kind' => 'silence', 'start' => 70, 'end' => 72],
            ['track_id' => $this->lead->id, 'start' => 150, 'end' => 151], // sin tipo = silencio
        ])->assertOk();

        $this->assertSame(['zone', 'silence', 'silence'], $this->lead->fresh()->silences->pluck('kind')->all());
        $this->assertSame('zone', $this->lead->fresh()->setting->region_mode);
        $this->assertTrue($this->lead->fresh()->setting->zones_off);

        $this->actingAs($this->owner)->get("/songs/{$this->song->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('tracks.0.mode', 'zone')
                ->where('tracks.0.zones_off', true)
                ->where('tracks.0.silences.0.kind', 'zone')
                ->where('tracks.0.silences.0.start', 60)
                ->where('tracks.0.silences.1.kind', 'silence')
                ->etc());
    }

    public function test_tracks_without_settings_default_to_silences_mode(): void
    {
        $this->lead->silences()->create(['start_seconds' => 1, 'end_seconds' => 2]);
        $this->actingAs($this->owner)->get("/songs/{$this->song->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('tracks.0.mode', 'silence')
                ->where('tracks.0.zones_off', false)
                ->where('tracks.0.silences.0.kind', 'silence')
                ->etc());
    }

    public function test_invalid_kind_or_mode_and_reversed_zone_are_rejected(): void
    {
        $this->save(['mode' => 'todo'], [['track_id' => $this->lead->id, 'kind' => 'loop', 'start' => 1, 'end' => 2]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tracks.0.mode', 'silences.0.kind']);

        $this->save([], [['track_id' => $this->lead->id, 'kind' => 'zone', 'start' => 9, 'end' => 3]])
            ->assertUnprocessable()
            ->assertJsonFragment(['El final de una zona activa debe ser posterior al inicio.']);
    }

    public function test_saved_mixes_keep_zones_and_old_mixes_still_load(): void
    {
        $settings = [
            'master' => 0.8,
            'tracks' => [['id' => $this->lead->id, 'volume' => 1, 'muted' => false, 'solo' => false, 'mode' => 'zone', 'zones_off' => false]],
            'silences' => [['track_id' => $this->lead->id, 'kind' => 'zone', 'start' => 10, 'end' => 20]],
            'show_original' => false,
            'range' => null,
        ];
        $mix = $this->actingAs($this->owner)->postJson("/songs/{$this->song->id}/mixes", ['name' => 'Solo los solos', 'settings' => $settings])
            ->assertCreated()
            ->json('mix');
        $this->assertSame('zone', $mix['settings']['silences'][0]['kind']);
        $this->assertSame('zone', $mix['settings']['tracks'][0]['mode']);

        // Mezcla de antes de las zonas: sin tipo ni modo → silencio.
        unset($settings['tracks'][0]['mode'], $settings['tracks'][0]['zones_off'], $settings['silences'][0]['kind']);
        $old = $this->actingAs($this->owner)->postJson("/songs/{$this->song->id}/mixes", ['name' => 'Antigua', 'settings' => $settings])
            ->assertCreated()
            ->json('mix');
        $this->assertSame('silence', $old['settings']['silences'][0]['kind']);
        $this->assertFalse($old['settings']['tracks'][0]['zones_off']);
    }
}
