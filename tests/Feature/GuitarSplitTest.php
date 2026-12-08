<?php

namespace Tests\Feature;

use App\Jobs\SeparateSong;
use App\Jobs\SplitGuitars;
use App\Models\Song;
use App\Models\User;
use App\Services\GuitarSplitter;
use App\Services\Separator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Guitarra solista / rítmica: preferencia, trabajo SplitGuitars, endpoints y argumentos del script. */
class GuitarSplitTest extends TestCase
{
    use RefreshDatabase;

    private string $models;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake(); // los trabajos se ejecutan a mano en cada test
        Storage::fake('audio');
        $this->models = sys_get_temp_dir().DIRECTORY_SEPARATOR.'acr_guit_'.uniqid();
        mkdir($this->models);
        // PHP hace de Python y el script falso hace de guitarras.py.
        config([
            'audio.guitars.python' => PHP_BINARY,
            'audio.guitars.script' => base_path('tests/Fixtures/fake_guitars.php'),
            'audio.guitars.models_dir' => $this->models,
            'audio.guitars.auto_download' => false,
        ]);
    }

    protected function tearDown(): void
    {
        @rmdir($this->models);
        parent::tearDown();
    }

    /** Canción separada con sus 6 pistas; la voz con ajustes del mezclador. */
    private function readySong(?User $user = null, string $original = 'audio'): Song
    {
        $song = Song::factory()->for($user ?? User::factory()->create())->ready()->create();
        $disk = Storage::disk('audio');
        $disk->put($song->originalPath(), $original);
        foreach (['vocals', 'drums', 'bass', 'guitar', 'piano', 'other'] as $i => $stem) {
            $track = $song->tracks()->create(['stem' => $stem, 'file_name' => "{$stem}.flac", 'size' => 5, 'position' => $i]);
            $disk->put($track->path(), 'falso');
        }
        $vocals = $song->tracks()->where('stem', 'vocals')->first();
        $vocals->setting()->updateOrCreate([], ['volume' => 0.3, 'muted' => true, 'solo' => false]);
        $vocals->silences()->create(['start_seconds' => 5, 'end_seconds' => 7]);

        return $song;
    }

    private function runJob(Song $song): void
    {
        (new SplitGuitars($song))->handle(app(GuitarSplitter::class));
    }

    public function test_split_replaces_only_the_guitar_track_and_keeps_other_settings(): void
    {
        $song = $this->readySong();
        SplitGuitars::enqueue($song, 'becruily');
        $this->runJob($song);

        $song->refresh();
        $this->assertSame(Song::STATUS_READY, $song->guitar_status);
        $stems = $song->tracks()->pluck('stem')->all();
        $this->assertSame(['vocals', 'drums', 'bass', 'guitar_rhythm', 'guitar_lead', 'piano', 'other'], $stems, 'en el orden de config/audio.php');
        $this->assertFalse(Storage::disk('audio')->exists($song->stemsDirectory().'/guitar.flac'), 'la guitarra entera se borra');
        $this->assertTrue(Storage::disk('audio')->exists($song->stemsDirectory().'/guitar_lead.flac'));
        $this->assertFalse(Storage::disk('audio')->exists($song->directory().'/guitarras'), 'la carpeta de trabajo se limpia');

        $vocals = $song->tracks()->where('stem', 'vocals')->first();
        $this->assertSame(0.3, (float) $vocals->setting->volume, 'los ajustes de las demás pistas no cambian');
        $this->assertTrue((bool) $vocals->setting->muted);
        $this->assertSame(1, $vocals->silences()->count());
        $this->assertStringContainsString("=== Guitarra solista / rítmica (becruily) ===\nDispositivo: cuda (GPU falsa) con fp16 · torch 2.11.0+cu128", $song->log);
        $this->assertSame('Solista', $song->tracks()->where('stem', 'guitar_lead')->first()->label());
    }

    public function test_a_failure_keeps_the_whole_guitar_and_explains_why(): void
    {
        $song = $this->readySong(original: 'FALLA');
        SplitGuitars::enqueue($song, 'htdemucs');
        $this->runJob($song);

        $song->refresh();
        $this->assertSame(Song::STATUS_FAILED, $song->guitar_status);
        $this->assertStringContainsString('no encaja', $song->guitar_error);
        $this->assertTrue($song->tracks()->where('stem', 'guitar')->exists());
        $this->assertFalse($song->tracks()->where('stem', 'guitar_lead')->exists());
        $this->assertTrue($song->canSplitGuitars(), 'se puede reintentar');
        $this->assertSame(Song::STATUS_READY, $song->status, 'la canción sigue lista');
    }

    public function test_canceled_split_does_nothing(): void
    {
        $song = $this->readySong();
        SplitGuitars::enqueue($song, 'becruily');
        $song->update(['guitar_status' => Song::STATUS_CANCELED]);
        $this->runJob($song);

        $this->assertTrue($song->tracks()->where('stem', 'guitar')->exists());
        $this->assertSame(Song::STATUS_CANCELED, $song->fresh()->guitar_status);
    }

    public function test_script_arguments_for_each_mode(): void
    {
        config(['audio.guitars.overlap' => 2, 'audio.separator.output_format' => 'FLAC']);
        $splitter = app(GuitarSplitter::class);

        $becruily = $splitter->process('in.mp3', 'out', 'becruily', 'g.flac', 60)->getCommandLine();
        $this->assertStringContainsString('--guitarra becruily', str_replace(["'", '"'], '', $becruily));
        $this->assertStringNotContainsString('--pista-guitarra', $becruily);
        $this->assertStringContainsString('--sin-descargar', $becruily, 'la carpeta de modelos del test no se toca');

        $fast = str_replace(["'", '"'], '', $splitter->process('in.mp3', 'out', 'htdemucs', 'g.flac', 60)->getCommandLine());
        $this->assertStringContainsString('--guitarra htdemucs --pista-guitarra g.flac', $fast);
        $this->assertStringContainsString('--modo modelo', $fast);
        $this->assertStringContainsString('--solapes 2', $fast);
        // Siempre WAV de 24 bits en la carpeta de trabajo; el FLAC de 16 bits lo hace StemEncoder.
        $this->assertStringContainsString('--formato WAV --pcm24', $fast);

        $pan = str_replace(["'", '"'], '', $splitter->process('in.mp3', 'out', 'paneo', null, 60)->getCommandLine());
        $this->assertStringContainsString('--guitarra becruily', $pan, 'sin pista de guitarra, se sacan con becruily');
        $this->assertStringContainsString('--modo paneo', $pan);
    }

    public function test_python_defaults_to_the_one_next_to_audio_separator(): void
    {
        config(['audio.guitars.python' => null, 'audio.separator.bin' => 'C:/sep/.venv/Scripts/audio-separator.exe']);

        $this->assertSame('C:'.DIRECTORY_SEPARATOR.'sep'.DIRECTORY_SEPARATOR.'.venv'.DIRECTORY_SEPARATOR.'Scripts'.DIRECTORY_SEPARATOR.'python.exe',
            str_replace('/', DIRECTORY_SEPARATOR, app(GuitarSplitter::class)->python()));
    }

    public function test_preference_is_saved_and_used_when_separating(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $prefs = $user->preferences();

        $this->actingAs($user)->put('/settings/preferences', [
            'separation_model' => $prefs->effectiveModel(),
            'guitar_split' => 'htdemucs',
            'songs_sort' => 'recent',
            'keyboard_shortcuts' => true,
            'master_volume' => 0.9,
            'chords_auto' => false,
            'upload_mode' => 'ask',
        ])->assertSessionHasNoErrors();
        $this->assertSame('htdemucs', $user->preferences()->fresh()->guitar_split);
        $this->assertSame(['model' => $prefs->effectiveModel(), 'guitar_split' => 'htdemucs'], $user->preferences()->fresh()->separationSettings());

        $this->actingAs($user)->put('/settings/preferences', [
            'separation_model' => $prefs->effectiveModel(), 'guitar_split' => 'inventado', 'songs_sort' => 'recent',
            'keyboard_shortcuts' => true, 'master_volume' => 0.9, 'chords_auto' => false, 'upload_mode' => 'ask',
        ])->assertSessionHasErrors('guitar_split');
    }

    public function test_separation_queues_the_guitar_split_when_requested(): void
    {
        Queue::fake();
        $models = sys_get_temp_dir().DIRECTORY_SEPARATOR.'acr_sep_'.uniqid();
        mkdir($models);
        file_put_contents($models.DIRECTORY_SEPARATOR.'htdemucs_6s.yaml', 'x');
        config(['audio.separator.bin' => PHP_BINARY, 'audio.separator.models_dir' => $models]);
        $script = file_get_contents(base_path('tests/Fixtures/fake_separator_original.php'));

        $with = Song::factory()->create(['model' => 'htdemucs_6s.yaml', 'guitar_split' => 'becruily']);
        Storage::disk('audio')->put($with->originalPath(), $script);
        $without = Song::factory()->create(['model' => 'htdemucs_6s.yaml']);
        Storage::disk('audio')->put($without->originalPath(), $script);

        (new SeparateSong($with))->handle(app(Separator::class));
        (new SeparateSong($without))->handle(app(Separator::class));

        $this->assertSame(Song::STATUS_READY, $with->fresh()->status);
        $this->assertSame(Song::STATUS_PENDING, $with->fresh()->guitar_status);
        Queue::assertPushedOn(SeparateSong::QUEUE, SplitGuitars::class, fn (SplitGuitars $job) => $job->song->is($with));
        Queue::assertPushed(SplitGuitars::class, 1);
        $this->assertNull($without->fresh()->guitar_status);

        unlink($models.DIRECTORY_SEPARATOR.'htdemucs_6s.yaml');
        rmdir($models);
    }

    public function test_endpoints_only_for_the_owner_and_only_when_possible(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $song = $this->readySong($owner);
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->postJson("/songs/{$song->id}/guitars")->assertForbidden();
        $this->actingAs($stranger)->getJson("/songs/{$song->id}/guitars")->assertForbidden();

        $this->actingAs($owner)->postJson("/songs/{$song->id}/guitars", ['mode' => 'nada'])->assertUnprocessable();
        $this->actingAs($owner)->postJson("/songs/{$song->id}/guitars", ['mode' => 'paneo'])
            ->assertOk()->assertJsonPath('guitar.status', 'pending')->assertJsonPath('guitar.mode', 'paneo');
        Queue::assertPushed(SplitGuitars::class, 1);
        $this->actingAs($owner)->postJson("/songs/{$song->id}/guitars")->assertUnprocessable(); // ya en cola

        $this->actingAs($owner)->postJson("/songs/{$song->id}/guitars/cancel")->assertOk()->assertJsonPath('guitar.status', 'canceled');

        // Sin pista de guitarra entera (ya dividida o modelo de 4 pistas): no se puede.
        $song->tracks()->where('stem', 'guitar')->delete();
        $this->actingAs($owner)->postJson("/songs/{$song->id}/guitars")->assertUnprocessable();

        $this->actingAs($owner)->get("/songs/{$song->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->where('guitar.can_split', false)->has('guitar.modes', 3));
    }
}
