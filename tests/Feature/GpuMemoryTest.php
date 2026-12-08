<?php

namespace Tests\Feature;

use App\Http\Resources\SongResource;
use App\Jobs\SeparateSong;
use App\Jobs\SplitGuitars;
use App\Models\Song;
use App\Models\User;
use App\Services\GpuMemory;
use App\Services\GuitarSplitter;
use App\Services\Separator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * «Memory allocation failure» (sin memoria en la GPU o el sistema): la separación
 * y la división de la guitarra reintentan una vez y, si se repite, muestran un
 * mensaje claro en español. Los procesos falsos imitan la salida real de CUDA.
 */
class GpuMemoryTest extends TestCase
{
    use RefreshDatabase;

    private string $models;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('audio');
        config(['audio.gpu_retry_wait' => 0]);

        $this->models = sys_get_temp_dir().DIRECTORY_SEPARATOR.'acr_oom_'.uniqid();
        mkdir($this->models);
        file_put_contents($this->models.DIRECTORY_SEPARATOR.'htdemucs_6s.yaml', 'x');
        config([
            'audio.separator.bin' => PHP_BINARY, // PHP ejecuta el "original", que hace de audio-separator
            'audio.separator.models_dir' => $this->models,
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

    /** Canción en cola cuyo "original" falla por memoria $fails veces. */
    private function pendingSong(int $fails, bool $otherError = false): Song
    {
        $song = Song::factory()->for(User::factory()->create())->create(['model' => 'htdemucs_6s.yaml']);
        $disk = Storage::disk('audio');
        $disk->put($song->originalPath(), file_get_contents(base_path('tests/Fixtures/fake_separator_oom.php')));
        $disk->put($song->directory().'/oom_fallos', (string) $fails);
        if ($otherError) {
            $disk->put($song->directory().'/error_normal', '1');
        }

        return $song;
    }

    private function attempts(Song $song): int
    {
        return strlen((string) Storage::disk('audio')->get($song->directory().'/intentos'));
    }

    public function test_memory_errors_are_recognized(): void
    {
        $this->assertTrue(GpuMemory::isOutOfMemory("Paso 1\nfatal   : Memory allocation failure\n"));
        $this->assertTrue(GpuMemory::isOutOfMemory('torch.OutOfMemoryError: CUDA out of memory. Tried to allocate 2.00 GiB'));
        $this->assertTrue(GpuMemory::isOutOfMemory('RuntimeError: CUDA error: out of memory'));
        $this->assertTrue(GpuMemory::isOutOfMemory('CUBLAS_STATUS_ALLOC_FAILED when calling cublasCreate(handle)'));
        $this->assertFalse(GpuMemory::isOutOfMemory('RuntimeError: el archivo del modelo está dañado'));
        $this->assertFalse(GpuMemory::isOutOfMemory('VRAM máxima: 3.2 GB'));
    }

    public function test_separation_retries_once_after_a_memory_failure_and_finishes(): void
    {
        $song = $this->pendingSong(fails: 1);

        (new SeparateSong($song))->handle(app(Separator::class));

        $song->refresh();
        $this->assertSame(Song::STATUS_READY, $song->status);
        $this->assertSame(2, $this->attempts($song));
        $this->assertSame(6, $song->tracks()->where('stem', '!=', 'original')->count());
        $this->assertStringContainsString(GpuMemory::RETRY_NOTE, $song->log, 'el log cuenta que se reintentó');
        $this->assertFalse(Storage::disk('audio')->exists($song->directory().'/work'));
    }

    public function test_separation_shows_a_clear_message_if_memory_fails_twice(): void
    {
        $song = $this->pendingSong(fails: 2);

        (new SeparateSong($song))->handle(app(Separator::class));

        $song->refresh();
        $this->assertSame(Song::STATUS_FAILED, $song->status);
        $this->assertSame(2, $this->attempts($song), 'solo un reintento');
        $this->assertSame(GpuMemory::MESSAGE, $song->error);
        $this->assertStringStartsWith('Memoria insuficiente', $song->error);
        $this->assertStringContainsString('Memory allocation failure', $song->log, 'el detalle técnico queda en «Ver log»');
        $this->assertFalse(Storage::disk('audio')->exists($song->directory().'/work'));

        // Lo que recibe la lista de canciones (junto al botón Reintentar).
        $this->assertSame(GpuMemory::MESSAGE, (new SongResource($song))->resolve(request())['error']);
        $this->actingAs($song->user)->postJson("/songs/{$song->id}/retry")->assertOk()->assertJsonPath('song.status', 'pending');
    }

    public function test_other_errors_are_not_retried(): void
    {
        $song = $this->pendingSong(fails: 0, otherError: true);

        (new SeparateSong($song))->handle(app(Separator::class));

        $song->refresh();
        $this->assertSame(Song::STATUS_FAILED, $song->status);
        $this->assertSame(1, $this->attempts($song));
        $this->assertStringContainsString('dañado', $song->error);
    }

    /** Canción separada cuyo audio hace fallar a guitarras.py por memoria $fails veces. */
    private function guitarSong(int $fails): Song
    {
        $song = Song::factory()->for(User::factory()->create())->ready()->create();
        $disk = Storage::disk('audio');
        $disk->put($song->originalPath(), 'SIN_MEMORIA');
        $disk->put($song->directory().'/oom_fallos', (string) $fails);
        foreach (['vocals', 'guitar'] as $i => $stem) {
            $track = $song->tracks()->create(['stem' => $stem, 'file_name' => "{$stem}.flac", 'size' => 5, 'position' => $i]);
            $disk->put($track->path(), 'falso');
        }
        SplitGuitars::enqueue($song, 'becruily');

        return $song;
    }

    public function test_guitar_split_retries_once_after_a_memory_failure(): void
    {
        $song = $this->guitarSong(fails: 1);

        (new SplitGuitars($song))->handle(app(GuitarSplitter::class));

        $song->refresh();
        $this->assertSame(Song::STATUS_READY, $song->guitar_status);
        $this->assertTrue($song->tracks()->where('stem', 'guitar_lead')->exists());
        $this->assertStringContainsString(GpuMemory::RETRY_NOTE, $song->log);
    }

    public function test_guitar_split_shows_a_clear_message_if_memory_fails_twice(): void
    {
        $song = $this->guitarSong(fails: 2);

        (new SplitGuitars($song))->handle(app(GuitarSplitter::class));

        $song->refresh();
        $this->assertSame(Song::STATUS_FAILED, $song->guitar_status);
        $this->assertSame(GpuMemory::MESSAGE, $song->guitar_error);
        $this->assertTrue($song->tracks()->where('stem', 'guitar')->exists(), 'la guitarra entera se queda');
        // Lo que muestra el recuadro de la guitarra en el mezclador.
        $this->actingAs($song->user)->getJson("/songs/{$song->id}/guitars")
            ->assertOk()->assertJsonPath('guitar.status', 'failed')->assertJsonPath('guitar.error', GpuMemory::MESSAGE);
    }
}
