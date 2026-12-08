<?php

namespace Tests\Feature;

use App\Jobs\SeparateSong;
use App\Jobs\SplitGuitars;
use App\Models\Song;
use App\Models\User;
use App\Services\GuitarSplitter;
use App\Services\QueueWatchdog;
use App\Services\Separator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Procesos que se cuelgan y procesos que escriben muchísima salida: ninguno
 * debe dejar el trabajo «Separando…» para siempre. Los procesos falsos son PHP
 * (hacen de audio-separator y de guitarras.py) y se ejecutan de verdad.
 */
class HungJobsTest extends TestCase
{
    use RefreshDatabase;

    private string $models;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('audio');
        $this->models = sys_get_temp_dir().DIRECTORY_SEPARATOR.'acr_hang_'.uniqid();
        mkdir($this->models);
        file_put_contents($this->models.DIRECTORY_SEPARATOR.'htdemucs_6s.yaml', 'x');
        config([
            'audio.separator.bin' => PHP_BINARY,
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

    private static function isAlive(int $pid): bool
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $p = new Process(['tasklist', '/FI', "PID eq {$pid}", '/NH', '/FO', 'CSV']);
            $p->run();

            return str_contains($p->getOutput(), "\"{$pid}\"");
        }

        return file_exists("/proc/{$pid}");
    }

    private static function waitUntilDead(int $pid, float $seconds = 10): bool
    {
        $deadline = microtime(true) + $seconds;
        while (self::isAlive($pid) && microtime(true) < $deadline) {
            usleep(200_000);
        }

        return ! self::isAlive($pid);
    }

    /** Canción separada (6 pistas falsas) cuyo "audio" decide qué hace guitarras.py. */
    private function separatedSong(string $original): Song
    {
        $song = Song::factory()->for(User::factory()->create())->ready()->create(['guitar_split' => 'becruily']);
        $disk = Storage::disk('audio');
        $disk->put($song->originalPath(), $original);
        foreach (['vocals', 'drums', 'bass', 'guitar', 'piano', 'other'] as $i => $stem) {
            $track = $song->tracks()->create(['stem' => $stem, 'file_name' => "{$stem}.flac", 'size' => 5, 'position' => $i]);
            $disk->put($track->path(), 'falso');
        }

        return $song;
    }

    // ----- Proceso colgado -----

    public function test_a_hung_separation_process_is_really_killed(): void
    {
        config(['audio.separator.stall_timeout' => 2]);
        $song = Song::factory()->create(['model' => 'htdemucs_6s.yaml']);
        $disk = Storage::disk('audio');
        // El "original" hace de audio-separator colgado y apunta su PID.
        $disk->put($song->originalPath(), "<?php file_put_contents(__DIR__.'/pid', (string) getmypid());\n"
            .substr(file_get_contents(base_path('tests/Fixtures/fake_separator_hang.php')), 5));

        $start = microtime(true);
        (new SeparateSong($song))->handle(app(Separator::class));

        $song->refresh();
        $this->assertLessThan(15, microtime(true) - $start);
        $this->assertSame(Song::STATUS_FAILED, $song->status);
        $this->assertStringContainsString('se colgó', $song->error);
        $this->assertStringContainsString('Reintentar', $song->error);
        $pid = (int) $disk->get($song->directory().'/pid');
        $this->assertGreaterThan(0, $pid);
        $this->assertTrue(self::waitUntilDead($pid), 'el proceso colgado (y sus hijos) se terminan de verdad');
    }

    public function test_a_hung_guitar_split_is_killed_and_offers_retry(): void
    {
        config(['audio.guitars.stall_timeout' => 2]);
        $song = $this->separatedSong('COLGADO');
        SplitGuitars::enqueue($song, 'becruily');

        $start = microtime(true);
        (new SplitGuitars($song))->handle(app(GuitarSplitter::class));

        $song->refresh();
        $this->assertLessThan(15, microtime(true) - $start, 'no espera los 60 s del proceso colgado');
        $this->assertSame(Song::STATUS_FAILED, $song->guitar_status);
        $this->assertStringContainsString('Se colgó', $song->guitar_error);
        $this->assertStringContainsString('27 %', $song->guitar_error);
        $this->assertNull($song->guitar_pid);
        $this->assertTrue($song->tracks()->where('stem', 'guitar')->exists(), 'la guitarra entera se queda');
        $this->assertFalse(Storage::disk('audio')->exists($song->directory().'/guitarras'));
        $this->assertTrue(self::waitUntilDead((int) Storage::disk('audio')->get($song->directory().'/pid')));

        // En la web: error con el botón Reintentar, que vuelve a ponerla en cola.
        $this->actingAs($song->user)->getJson("/songs/{$song->id}/guitars")
            ->assertOk()->assertJsonPath('guitar.status', 'failed');
        $this->actingAs($song->user)->postJson("/songs/{$song->id}/guitars", ['mode' => 'becruily'])
            ->assertOk()->assertJsonPath('guitar.status', 'pending');
    }

    /**
     * El worker se congela o se cierra a mitad de la división (sin latido):
     * el vigilante mata el Python, la marca como interrumpida, quita su
     * trabajo de la cola y libera la GPU, sin cerrar ninguna ventana.
     */
    public function test_watchdog_kills_a_guitar_split_whose_worker_stopped_beating(): void
    {
        config(['queue.default' => 'database']);
        $song = $this->separatedSong('audio');
        Queue::connection('database')->push(new SplitGuitars($song));
        // Como el guitarras.py real: la ruta de la canción en su línea de comandos.
        $input = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, Storage::disk('audio')->path($song->originalPath()));
        $python = new Process([PHP_BINARY, '-r', 'sleep(60);', $input]);
        $python->start();
        usleep(300_000);
        Song::whereKey($song->id)->update(['guitar_status' => Song::STATUS_PROCESSING, 'guitar_pid' => $python->getPid()]);
        Cache::put(SplitGuitars::beatKey($song->id), now()->subMinutes(5)->timestamp, 600);
        Cache::lock('laravel-queue-overlap:'.QueueWatchdog::SEPARATION_LOCK, 3600)->get();

        QueueWatchdog::check();

        $song->refresh();
        $this->assertSame(Song::STATUS_FAILED, $song->guitar_status);
        $this->assertSame(QueueWatchdog::GUITAR_INTERRUPTED, $song->guitar_error);
        $this->assertNull($song->guitar_pid);
        $deadline = microtime(true) + 10;
        while ($python->isRunning() && microtime(true) < $deadline) {
            usleep(100_000);
        }
        $this->assertFalse($python->isRunning(), 'el Python colgado se termina');
        $this->assertSame(0, DB::table('jobs')->count(), 'su trabajo sale de la cola');
        $this->assertTrue(Cache::lock('laravel-queue-overlap:'.QueueWatchdog::SEPARATION_LOCK, 10)->get(), 'la GPU queda libre');
        $this->assertTrue($song->canSplitGuitars(), 'se puede reintentar');
    }

    public function test_watchdog_leaves_a_beating_guitar_split_alone(): void
    {
        $song = $this->separatedSong('audio');
        $song->update(['guitar_status' => Song::STATUS_PROCESSING]);
        Cache::put(SplitGuitars::beatKey($song->id), now()->timestamp, 600);

        QueueWatchdog::check();

        $this->assertSame(Song::STATUS_PROCESSING, $song->fresh()->guitar_status);
    }

    // ----- Mucha salida -----

    public function test_a_separation_that_writes_a_lot_of_output_finishes(): void
    {
        $song = Song::factory()->create(['model' => 'htdemucs_6s.yaml']);
        Storage::disk('audio')->put($song->originalPath(), file_get_contents(base_path('tests/Fixtures/fake_separator_flood.php')));

        $start = microtime(true);
        (new SeparateSong($song))->handle(app(Separator::class));

        $song->refresh();
        $this->assertLessThan(60, microtime(true) - $start);
        $this->assertSame(Song::STATUS_READY, $song->status, (string) $song->error);
        $this->assertSame(6, $song->tracks()->where('stem', '!=', 'original')->count());
        // Unos 24 MB de salida: el log guarda solo el final, sin barras repintadas.
        $this->assertLessThan(500_000, strlen($song->log));
        $this->assertStringContainsString('aviso falso número 12000', $song->log);
        $this->assertStringNotContainsString("\r", $song->log);
    }

    public function test_a_guitar_split_that_writes_a_lot_of_output_finishes(): void
    {
        $song = $this->separatedSong('MUCHA_SALIDA');
        SplitGuitars::enqueue($song, 'becruily');

        (new SplitGuitars($song))->handle(app(GuitarSplitter::class));

        $song->refresh();
        $this->assertSame(Song::STATUS_READY, $song->guitar_status, (string) $song->guitar_error);
        $this->assertTrue($song->tracks()->where('stem', 'guitar_lead')->exists());
        $this->assertStringContainsString('aviso 8000', $song->log);
        $this->assertLessThan(300_000, strlen($song->log));
    }
}
