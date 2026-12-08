<?php

namespace Tests\Feature;

use App\Jobs\SeparateSong;
use App\Jobs\SplitGuitars;
use App\Models\Song;
use App\Models\User;
use App\Services\GuitarSplitter;
use App\Services\Separator;
use App\Services\StemEncoder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Fase A: el trabajo interno va en WAV y las pistas finales en FLAC de 16 bits
 * (sin dither); los originales se quedan como están. Usa FFmpeg de verdad.
 */
class StemFlacTest extends TestCase
{
    use RefreshDatabase;

    private string $models;

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('tests/Fixtures/wav24.php');
        Queue::fake();
        Storage::fake('audio');
        $this->models = sys_get_temp_dir().DIRECTORY_SEPARATOR.'acr_flac_'.uniqid();
        mkdir($this->models);
        file_put_contents($this->models.DIRECTORY_SEPARATOR.'htdemucs_6s.yaml', 'x');
        config([
            'audio.separator.bin' => PHP_BINARY,
            'audio.separator.models_dir' => $this->models,
            'audio.separator.output_format' => 'FLAC',
            'audio.guitars.python' => PHP_BINARY,
            'audio.guitars.script' => base_path('tests/Fixtures/fake_guitars.php'),
            'audio.guitars.models_dir' => $this->models,
            'audio.guitars.auto_download' => false,
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->models.DIRECTORY_SEPARATOR.'htdemucs_6s.yaml');
        @rmdir($this->models);
        parent::tearDown();
    }

    /** El audio-separator falso, con la ruta de los fixtures ya puesta. */
    private function fakeSeparator(): string
    {
        return str_replace("getenv('ACR_FIXTURES')", var_export(base_path('tests/Fixtures'), true),
            file_get_contents(base_path('tests/Fixtures/fake_separator_wav.php')));
    }

    /** FLAC de 24 bits de verdad (como las pistas de antes de la fase A). */
    private function flac24(string $path): void
    {
        $wav = $path.'.src.wav';
        acr_write_wav24($wav, 1.0);
        (new Process(['ffmpeg', '-v', 'error', '-y', '-i', $wav, '-c:a', 'flac', '-sample_fmt', 's32', $path]))->mustRun();
        unlink($wav);
    }

    public function test_encoder_writes_a_16_bit_flac_and_never_breaks_the_target(): void
    {
        $dir = Storage::disk('audio')->path('');
        acr_write_wav24($dir.'in.wav', 1.0);

        $this->assertNull(StemEncoder::toFlac16($dir.'in.wav', $dir.'out.flac'));
        $info = StemEncoder::probe($dir.'out.flac');
        $this->assertSame(['codec' => 'flac', 'bits' => 16], ['codec' => $info['codec'], 'bits' => $info['bits']]);
        $this->assertEqualsWithDelta(1.0, $info['duration'], 0.01);
        $this->assertTrue(StemEncoder::isFlac16($dir.'out.flac'));

        // Sin dither: el silencio digital sigue siendo silencio exacto (nada de ruido añadido).
        file_put_contents($dir.'silence.wav', substr(file_get_contents($dir.'in.wav'), 0, 44).str_repeat("\0", 6 * 44100));
        $this->assertNull(StemEncoder::toFlac16($dir.'silence.wav', $dir.'silence.flac'));
        $p = new Process(['ffmpeg', '-v', 'info', '-i', $dir.'silence.flac', '-af', 'astats=measure_overall=Peak_level:measure_perchannel=none', '-f', 'null', '-']);
        $p->run();
        $this->assertMatchesRegularExpression('/Peak level dB: -inf/', $p->getErrorOutput());

        // Un archivo que no es audio: error, y el destino anterior queda intacto.
        file_put_contents($dir.'bad.wav', 'no es audio');
        file_put_contents($dir.'keep.flac', 'anterior');
        $this->assertNotNull(StemEncoder::toFlac16($dir.'bad.wav', $dir.'keep.flac'));
        $this->assertSame('anterior', file_get_contents($dir.'keep.flac'));
        $this->assertFileDoesNotExist($dir.'keep.flac.tmp.flac');
    }

    public function test_separation_works_in_wav_and_saves_16_bit_flac_stems(): void
    {
        $song = Song::factory()->for(User::factory()->create())->create(['model' => 'htdemucs_6s.yaml']);
        $disk = Storage::disk('audio');
        $disk->put($song->originalPath(), $this->fakeSeparator());

        (new SeparateSong($song))->handle(app(Separator::class));

        $song->refresh();
        $this->assertSame(Song::STATUS_READY, $song->status, (string) $song->error);
        $this->assertSame('WAV', $disk->get($song->directory().'/formato'), 'audio-separator escribe WAV');
        $tracks = $song->tracks()->where('stem', '!=', 'original')->get();
        $this->assertCount(6, $tracks);
        foreach ($tracks as $track) {
            $this->assertSame($track->stem.'.flac', $track->file_name);
            $this->assertTrue(StemEncoder::isFlac16($disk->path($track->path())), "{$track->stem} en FLAC de 16 bits");
            $this->assertSame($disk->size($track->path()), $track->size);
        }
        $this->assertSame([], $disk->files($song->stemsDirectory().'/*.wav'));
        $this->assertFalse($disk->exists($song->directory().'/work'));
        $this->assertStringNotContainsString('Aviso', $song->log);
    }

    public function test_guitar_split_saves_16_bit_flac(): void
    {
        $song = Song::factory()->for(User::factory()->create())->ready()->create();
        $disk = Storage::disk('audio');
        $disk->put($song->originalPath(), 'audio');
        $guitar = $song->tracks()->create(['stem' => 'guitar', 'file_name' => 'guitar.flac', 'size' => 5, 'position' => 3]);
        $disk->put($guitar->path(), 'falso');
        SplitGuitars::enqueue($song, 'becruily');

        (new SplitGuitars($song))->handle(app(GuitarSplitter::class));

        $song->refresh();
        $this->assertSame(Song::STATUS_READY, $song->guitar_status, (string) $song->guitar_error);
        foreach (['guitar_lead', 'guitar_rhythm'] as $stem) {
            $track = $song->tracks()->where('stem', $stem)->first();
            $this->assertSame("{$stem}.flac", $track->file_name);
            $this->assertTrue(StemEncoder::isFlac16($disk->path($track->path())));
        }
    }

    public function test_wav_setting_keeps_the_work_files_as_they_are(): void
    {
        config(['audio.separator.output_format' => 'WAV']);
        $song = Song::factory()->for(User::factory()->create())->create(['model' => 'htdemucs_6s.yaml']);
        Storage::disk('audio')->put($song->originalPath(), $this->fakeSeparator());

        (new SeparateSong($song))->handle(app(Separator::class));

        $this->assertSame(['vocals.wav'], $song->tracks()->where('stem', 'vocals')->pluck('file_name')->all());
    }

    public function test_command_converts_old_stems_and_never_touches_originals(): void
    {
        $disk = Storage::disk('audio');
        $song = Song::factory()->for(User::factory()->create())->ready()->create(['original_ext' => 'flac']);
        $this->flac24($disk->path('').'tmp24.flac');
        $disk->put($song->originalPath(), $disk->get('tmp24.flac'));
        $song->tracks()->create(['stem' => 'original', 'file_name' => 'original.flac', 'size' => 1, 'position' => 0]);
        $disk->makeDirectory($song->stemsDirectory());
        $this->flac24($disk->path($song->stemsDirectory().'/vocals.flac'));
        acr_write_wav24($disk->path($song->stemsDirectory().'/drums.wav'), 1.0);
        $vocals = $song->tracks()->create(['stem' => 'vocals', 'file_name' => 'vocals.flac', 'size' => $disk->size($song->stemsDirectory().'/vocals.flac'), 'position' => 1]);
        $drums = $song->tracks()->create(['stem' => 'drums', 'file_name' => 'drums.wav', 'size' => $disk->size($song->stemsDirectory().'/drums.wav'), 'position' => 2]);
        $busy = Song::factory()->for($song->user)->ready()->create(['guitar_status' => Song::STATUS_PROCESSING]);
        $disk->makeDirectory($busy->stemsDirectory());
        $this->flac24($disk->path($busy->stemsDirectory().'/bass.flac'));
        $busy->tracks()->create(['stem' => 'bass', 'file_name' => 'bass.flac', 'size' => 1, 'position' => 1]);
        $originalBefore = md5($disk->get($song->originalPath()));
        $wavSize = $drums->size;

        // --simular no cambia nada.
        $this->artisan('audio:flac16', ['--simular' => true])->expectsOutputToContain('Se convertirían 2 pistas')->assertSuccessful();
        $this->assertFalse(StemEncoder::isFlac16($disk->path($vocals->path())));

        $this->artisan('audio:flac16')->expectsOutputToContain('Convertidas 2 pistas')
            ->expectsOutputToContain('Se saltaron 1')->assertSuccessful();

        $vocals->refresh();
        $drums->refresh();
        $this->assertTrue(StemEncoder::isFlac16($disk->path($vocals->path())));
        $this->assertSame('drums.flac', $drums->file_name, 'un WAV pasa a .flac');
        $this->assertFalse($disk->exists($song->stemsDirectory().'/drums.wav'));
        $this->assertLessThan($wavSize, $drums->size);
        $this->assertSame($disk->size($drums->path()), $drums->size);
        $this->assertSame($originalBefore, md5($disk->get($song->originalPath())), 'el original no se toca');
        $this->assertFalse(StemEncoder::isFlac16($disk->path($busy->stemsDirectory().'/bass.flac')), 'la canción en proceso se salta');

        // Otra vez: nada que hacer.
        $this->artisan('audio:flac16')->expectsOutputToContain('ya están en FLAC de 16 bits')->assertSuccessful();
    }
}
