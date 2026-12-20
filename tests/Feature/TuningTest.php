<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeChords;
use App\Jobs\DetectTuning;
use App\Models\Song;
use App\Models\User;
use App\Services\ChordEngine;
use App\Services\TuningDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Afinación de referencia: endpoints, trabajo DetectTuning y su uso en el análisis de acordes. */
class TuningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake(); // los trabajos se ejecutan a mano
        Storage::fake('audio');
        // PHP hace de Python y el script falso hace de afinacion.py.
        config([
            'audio.tuning.python' => PHP_BINARY,
            'audio.tuning.script' => base_path('tests/Fixtures/fake_afinacion.php'),
        ]);
    }

    private function readySong(?User $user = null, string $content = 'audio'): Song
    {
        $song = Song::factory()->for($user ?? User::factory()->create())->ready()->create();
        $disk = Storage::disk('audio');
        $original = $song->tracks()->create(['stem' => 'original', 'file_name' => 'original.mp3', 'size' => 8, 'position' => 99]);
        $disk->put($original->path(), 'original');
        foreach (['vocals', 'drums', 'bass', 'other'] as $i => $stem) {
            $track = $song->tracks()->create(['stem' => $stem, 'file_name' => "{$stem}.flac", 'size' => 5, 'position' => $i]);
            $disk->put($track->path(), $content);
        }

        return $song->fresh();
    }

    private function runJob(Song $song): void
    {
        (new DetectTuning($song))->handle(app(TuningDetector::class));
    }

    public function test_detect_measures_and_saves_the_tuning(): void
    {
        $song = $this->readySong();
        $this->actingAs($song->user)->postJson(route('songs.tuning.detect', $song))
            ->assertOk()->assertJsonPath('tuning.status', 'pending')->assertJsonPath('tuning.detected', null);
        Queue::assertPushedOn(AnalyzeChords::QUEUE, DetectTuning::class);

        $this->runJob($song);
        $song->refresh();
        $this->assertSame('ready', $song->tuning_status, (string) $song->tuning_error);
        $this->assertSame(12.3, $song->tuning_cents);
        $this->assertSame(443.1, $song->tuning_hz);
        $this->assertSame(0.82, $song->tuning_confidence);

        // Se analizan las pistas separadas (el script descarta batería y voz), nunca el original.
        $args = json_decode(Storage::disk('audio')->get($song->stemsDirectory().'/args.json'), true);
        $this->assertSame('detectar', $args[0]);
        $this->assertEmpty(preg_grep('/^original=/', $args));
        $this->assertNotEmpty(preg_grep('/^bass=/', $args));

        $this->getJson(route('songs.tuning.show', $song))->assertOk()
            ->assertJsonPath('tuning.detected.cents', 12.3)
            ->assertJsonPath('tuning.detected.in_tune', false);
        $this->get(route('songs.show', $song))->assertOk()
            ->assertInertia(fn ($p) => $p->where('tuning.detected.hz', 443.1));
    }

    public function test_unseparated_song_uses_the_original(): void
    {
        $song = Song::factory()->for(User::factory()->create())->create(['status' => Song::STATUS_NONE]);
        $track = $song->tracks()->create(['stem' => 'original', 'file_name' => 'original.mp3', 'size' => 8, 'position' => 0]);
        Storage::disk('audio')->put($track->path(), 'audio');
        $this->assertSame(['original'], array_keys(app(TuningDetector::class)->inputs($song)));
    }

    public function test_failure_explains_and_keeps_the_previous_value(): void
    {
        $song = $this->readySong(null, 'FALLA');
        $song->update(['tuning_cents' => -4.0, 'tuning_hz' => 439.0]);
        $this->actingAs($song->user)->postJson(route('songs.tuning.detect', $song))->assertOk();
        $this->runJob($song);
        $song->refresh();
        $this->assertSame('failed', $song->tuning_status);
        $this->assertStringContainsString('audio dañado', $song->tuning_error);
        $this->assertSame(-4.0, $song->tuning_cents);
    }

    public function test_cancel_and_only_one_at_a_time(): void
    {
        $song = $this->readySong();
        $this->actingAs($song->user)->postJson(route('songs.tuning.detect', $song))->assertOk();
        $this->postJson(route('songs.tuning.detect', $song))->assertStatus(422);
        $this->postJson(route('songs.tuning.cancel', $song))->assertOk()->assertJsonPath('tuning.status', 'canceled');
        $this->runJob($song);
        $this->assertNull($song->fresh()->tuning_cents);
        $this->postJson(route('songs.tuning.cancel', $song))->assertStatus(422);
    }

    public function test_only_the_owner(): void
    {
        $song = $this->readySong();
        $this->actingAs(User::factory()->create());
        $this->getJson(route('songs.tuning.show', $song))->assertForbidden();
        $this->postJson(route('songs.tuning.detect', $song))->assertForbidden();
        $this->postJson(route('songs.tuning.cancel', $song))->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_chord_analysis_receives_the_tuning_only_when_out_of_tune(): void
    {
        $engine = app(ChordEngine::class);
        $args = fn (?float $cents) => array_map(fn ($a) => trim($a, "'\""), explode(' ', $engine->process(['a.flac'], 10, false, $cents)->getCommandLine()));
        $this->assertContains('--afinacion', $args(12.3));
        $this->assertContains('12.3', $args(12.3));
        $this->assertNotContains('--afinacion', $args(3.0));
        $this->assertNotContains('--afinacion', $args(null));
    }
}
