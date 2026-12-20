<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeChords;
use App\Jobs\TransposeSong;
use App\Models\Song;
use App\Models\User;
use App\Services\ChordEngine;
use App\Services\PitchEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Afinación y cambio de tono: endpoints, trabajo TransposeSong, caché, audio servido y descarga. */
class PitchTest extends TestCase
{
    use RefreshDatabase;

    private const STEMS = ['vocals', 'drums', 'bass', 'guitar', 'piano', 'other'];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake(); // los trabajos se ejecutan a mano
        Storage::fake('audio');
        // PHP hace de Python y el script falso hace de afinacion.py.
        config([
            'audio.pitch.python' => PHP_BINARY,
            'audio.pitch.script' => base_path('tests/Fixtures/fake_afinacion.php'),
            'audio.pitch.rubberband' => base_path('no-existe/rubberband.exe'),
        ]);
    }

    private function readySong(?User $user = null, string $content = 'audio'): Song
    {
        $song = Song::factory()->for($user ?? User::factory()->create())->ready()->create();
        $disk = Storage::disk('audio');
        $disk->put($song->originalPath(), 'original');
        $song->tracks()->create(['stem' => 'original', 'file_name' => 'original.mp3', 'size' => 8, 'position' => 99]);
        foreach (self::STEMS as $i => $stem) {
            $track = $song->tracks()->create(['stem' => $stem, 'file_name' => "{$stem}.flac", 'size' => 5, 'position' => $i]);
            $disk->put($track->path(), $content);
        }

        return $song->fresh();
    }

    private function runJob(Song $song): void
    {
        (new TransposeSong($song))->handle(app(PitchEngine::class));
    }

    public function test_detect_measures_the_tuning(): void
    {
        $song = $this->readySong();
        $this->actingAs($song->user)->postJson(route('songs.pitch.detect', $song))
            ->assertOk()->assertJsonPath('pitch.status', 'pending')->assertJsonPath('pitch.action', 'detect');
        Queue::assertPushedOn(AnalyzeChords::QUEUE, TransposeSong::class);

        $this->runJob($song);
        $song->refresh();
        $this->assertSame(12.3, $song->tuning_cents);
        $this->assertSame(443.1, $song->tuning_hz);
        $this->assertSame('ready', $song->pitch_status);
        $this->assertNull($song->pitch_version); // medir no cambia lo que suena

        $state = $song->pitchState();
        $this->assertFalse($state['tuning']['in_tune']);
        $this->assertSame(['vocals', 'bass', 'guitar', 'piano', 'other'], $state['stems']); // sin batería por defecto
    }

    public function test_transpose_detects_first_then_shifts_in_one_step_and_serves_the_new_audio(): void
    {
        $song = $this->readySong();
        $this->actingAs($song->user)->postJson(route('songs.pitch.apply', $song), [
            'semitones' => 2, 'fix' => true, 'stems' => ['vocals', 'bass', 'other'],
        ])->assertOk()->assertJsonPath('pitch.status', 'pending');

        $this->runJob($song);
        $song->refresh();
        $this->assertSame('ready', $song->pitch_status, (string) $song->pitch_error);
        $this->assertSame(12.3, $song->tuning_cents);
        $this->assertMatchesRegularExpression(PitchEngine::VERSION_PATTERN, $song->pitch_version);
        $this->assertStringStartsWith('+2st_440_', $song->pitch_version);
        $this->assertSame(0.8, $song->pitch_verify_cents);

        // Un solo paso: semitonos y cents van juntos al script, con las pistas elegidas.
        $args = json_decode(Storage::disk('audio')->get($song->stemsDirectory().'/args.json'), true);
        $this->assertSame('transponer', $args[0]);
        $this->assertSame('2', $args[array_search('--semitonos', $args) + 1]);
        $this->assertSame('12.3', $args[array_search('--cents', $args) + 1]);
        $this->assertContains('--corregir', $args);
        $this->assertSame('vocals,bass,other', $args[array_search('--mover', $args) + 1]);
        $this->assertEmpty(preg_grep('/^original=/', $args)); // el original no se transpone

        // El mezclador carga las pistas transpuestas; el original sigue igual.
        $vocals = $song->tracks()->where('stem', 'vocals')->first();
        $original = $song->tracks()->where('stem', 'original')->first();
        $urls = $this->getJson(route('songs.pitch.show', $song))->assertOk()->json('urls');
        $this->assertStringContainsString('tono='.urlencode($song->pitch_version), $urls[$vocals->id]);
        $this->assertStringNotContainsString('tono=', $urls[$original->id]);
        $this->get($urls[$vocals->id])->assertOk();
        $this->assertSame('transpuesta vocals 2', $this->get($urls[$vocals->id])->streamedContent());

        $page = $this->get(route('songs.show', $song))->assertOk();
        $page->assertInertia(fn ($p) => $p->where('pitch.active_semitones', 2)->where('pitch.active_fix', true));
    }

    public function test_cached_version_is_instant_and_zero_without_fix_goes_back_to_the_original(): void
    {
        $song = $this->readySong();
        $user = $song->user;
        $this->actingAs($user)->postJson(route('songs.pitch.apply', $song), ['semitones' => -3, 'fix' => false, 'stems' => ['bass']]);
        $this->runJob($song);
        $first = $song->fresh()->pitch_version;
        $this->assertStringStartsWith('-3st_', $first);

        $this->postJson(route('songs.pitch.apply', $song), ['semitones' => 0, 'fix' => false, 'stems' => ['bass']])
            ->assertOk()->assertJsonPath('pitch.version', null);

        Queue::fake();
        $this->postJson(route('songs.pitch.apply', $song), ['semitones' => -3, 'fix' => false, 'stems' => ['bass']])
            ->assertOk()->assertJsonPath('pitch.status', 'ready')->assertJsonPath('pitch.version', $first);
        Queue::assertNothingPushed();
    }

    public function test_validation_range_and_stems(): void
    {
        $song = $this->readySong();
        $this->actingAs($song->user);
        $this->postJson(route('songs.pitch.apply', $song), ['semitones' => 13, 'fix' => false, 'stems' => ['bass']])
            ->assertStatus(422)->assertJsonValidationErrors('semitones');
        $this->postJson(route('songs.pitch.apply', $song), ['semitones' => 2, 'fix' => false, 'stems' => ['guitar_lead']])
            ->assertStatus(422)->assertJsonValidationErrors('stems.0');
        $this->postJson(route('songs.pitch.apply', $song), ['semitones' => 2, 'fix' => false, 'stems' => []])
            ->assertStatus(422)->assertJsonPath('message', 'Elige al menos una pista para transponer.');
        $this->postJson(route('songs.pitch.apply', $song), ['semitones' => -12, 'fix' => false, 'stems' => ['bass']])->assertOk();
    }

    public function test_only_the_owner(): void
    {
        $song = $this->readySong();
        $other = User::factory()->create();
        $this->actingAs($other);
        $this->getJson(route('songs.pitch.show', $song))->assertForbidden();
        $this->postJson(route('songs.pitch.detect', $song))->assertForbidden();
        $this->postJson(route('songs.pitch.apply', $song), ['semitones' => 1, 'fix' => false, 'stems' => ['bass']])->assertForbidden();
        $this->postJson(route('songs.pitch.cancel', $song))->assertForbidden();
        $this->get(route('songs.pitch.download', $song))->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_a_bad_version_name_is_never_served(): void
    {
        $song = $this->readySong();
        $track = $song->tracks()->where('stem', 'bass')->first();
        $this->actingAs($song->user)
            ->get(route('songs.tracks.audio', [$song, $track, 'tono' => '../../2/5/stems']))->assertNotFound();
        $this->get(route('songs.tracks.audio', [$song, $track, 'tono' => '+2st_440_00000000']))->assertNotFound();
    }

    public function test_failure_keeps_the_current_sound_and_explains(): void
    {
        $song = $this->readySong(null, 'FALLA');
        $this->actingAs($song->user)->postJson(route('songs.pitch.apply', $song), ['semitones' => 1, 'fix' => false, 'stems' => ['bass']]);
        $this->runJob($song);
        $song->refresh();
        $this->assertSame('failed', $song->pitch_status);
        $this->assertStringContainsString('audio dañado', $song->pitch_error);
        $this->assertNull($song->pitch_version);
        $this->assertFalse(Storage::disk('audio')->exists($song->directory().'/tono/'.$song->pitch_version.'.tmp'));
    }

    public function test_cancel(): void
    {
        $song = $this->readySong();
        $this->actingAs($song->user)->postJson(route('songs.pitch.apply', $song), ['semitones' => 1, 'fix' => false, 'stems' => ['bass']]);
        $this->postJson(route('songs.pitch.cancel', $song))->assertOk()->assertJsonPath('pitch.status', 'canceled');
        $this->runJob($song);
        $this->assertNull($song->fresh()->pitch_version);
        $this->postJson(route('songs.pitch.cancel', $song))->assertStatus(422);
    }

    public function test_download_zip_with_the_change_in_the_name(): void
    {
        $song = $this->readySong();
        $song->update(['title' => 'Mi canción']);
        $this->actingAs($song->user)->get(route('songs.pitch.download', $song))->assertStatus(422);

        $this->postJson(route('songs.pitch.apply', $song), ['semitones' => 2, 'fix' => true, 'stems' => ['vocals', 'bass']]);
        $this->runJob($song);
        $response = $this->get(route('songs.pitch.download', $song))->assertOk();
        $this->assertStringContainsString('Mi_cancion_+2st_440.zip', $response->headers->get('content-disposition'));
    }

    public function test_new_stems_discard_the_transposed_versions(): void
    {
        $song = $this->readySong();
        $this->actingAs($song->user)->postJson(route('songs.pitch.apply', $song), ['semitones' => 2, 'fix' => false, 'stems' => ['bass']]);
        $this->runJob($song);
        $this->assertNotNull($song->fresh()->pitch_version);

        // Dividir la guitarra (o volver a separar) cambia las pistas.
        $song->tracks()->create(['stem' => 'guitar_lead', 'file_name' => 'guitar_lead.flac', 'size' => 5, 'position' => 4]);
        $this->assertNull($song->fresh()->pitch_version);
        $this->assertFalse(Storage::disk('audio')->exists($song->directory().'/tono'));
    }

    public function test_unseparated_song_transposes_the_original(): void
    {
        $song = Song::factory()->for(User::factory()->create())->create(['status' => Song::STATUS_NONE]);
        $disk = Storage::disk('audio');
        $track = $song->tracks()->create(['stem' => 'original', 'file_name' => 'original.mp3', 'size' => 8, 'position' => 0]);
        $disk->put($track->path(), 'audio');
        $engine = app(PitchEngine::class);
        $this->assertSame(['original'], $engine->stems($song));
        $this->assertSame(['original'], array_keys($engine->inputs($song)));
    }

    public function test_chord_analysis_receives_the_tuning_only_when_out_of_tune(): void
    {
        $engine = app(ChordEngine::class);
        $this->assertContains('--afinacion', self::args($engine, 12.3));
        $this->assertContains('12.3', self::args($engine, 12.3));
        $this->assertNotContains('--afinacion', self::args($engine, 3.0));
        $this->assertNotContains('--afinacion', self::args($engine, null));
    }

    /** @return array<int, string> */
    private static function args(ChordEngine $engine, ?float $cents): array
    {
        return array_map(fn ($a) => trim($a, "'\""), explode(' ', $engine->process(['a.flac'], 10, false, $cents)->getCommandLine()));
    }
}
