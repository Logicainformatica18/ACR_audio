<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeChords;
use App\Jobs\DownloadYoutube;
use App\Jobs\SeparateSong;
use App\Jobs\SplitGuitars;
use App\Models\Song;
use App\Models\User;
use App\Services\QueueRecovery;
use App\Services\QueueWatchdog;
use App\Services\WorkerCodeVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Recuperación al arrancar los workers (php artisan audio:recuperar): las
 * canciones que quedaron a medias por cerrar las ventanas de iniciar.bat
 * reanudan los pasos que faltan, una vez; si no se puede, error claro.
 */
class QueueRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database']); // la recuperación mira la tabla jobs
        Queue::fake();
        Storage::fake('audio');
    }

    private function song(array $attributes = [], bool $withOriginal = true): Song
    {
        $song = Song::factory()->for(User::factory()->create())->create($attributes);
        if ($withOriginal) {
            Storage::disk('audio')->put($song->originalPath(), 'audio');
        }

        return $song;
    }

    private function deadSeparation(): Song
    {
        return $this->song([
            'status' => Song::STATUS_PROCESSING,
            'started_at' => now()->subMinutes(5),
            'heartbeat_at' => now()->subMinutes(4),
            'chords_status' => Song::CHORDS_WAITING,
        ]);
    }

    private function separatedWithGuitar(array $attributes = []): Song
    {
        $song = Song::factory()->for(User::factory()->create())->ready()->create(['guitar_split' => 'becruily', ...$attributes]);
        Storage::disk('audio')->put($song->originalPath(), 'audio');
        $track = $song->tracks()->create(['stem' => 'guitar', 'file_name' => 'guitar.flac', 'size' => 5, 'position' => 3]);
        Storage::disk('audio')->put($track->path(), 'falso');

        return $song;
    }

    public function test_an_interrupted_separation_is_resumed_once(): void
    {
        $song = $this->deadSeparation();
        Storage::disk('audio')->put($song->directory().'/work/a_medias.flac', 'x');
        Cache::lock('laravel-queue-overlap:'.QueueWatchdog::SEPARATION_LOCK, 3600)->get();

        $report = QueueRecovery::run();

        $song->refresh();
        $this->assertSame(Song::STATUS_PENDING, $song->status);
        $this->assertSame(QueueRecovery::RESUMED_NOTE, $song->log);
        $this->assertSame(Song::CHORDS_WAITING, $song->chords_status, 'los acordes siguen esperando a la separación');
        $this->assertFalse(Storage::disk('audio')->exists($song->directory().'/work'));
        Queue::assertPushed(SeparateSong::class, fn ($job) => $job->song->is($song));
        $this->assertTrue(Cache::lock('laravel-queue-overlap:'.QueueWatchdog::SEPARATION_LOCK, 10)->get(), 'la GPU queda libre');
        $this->assertStringContainsString('se reanuda la separación', implode("\n", $report));

        // Se vuelve a interrumpir: ya no se reanuda sola; error claro y Reintentar.
        Song::whereKey($song->id)->update(['status' => Song::STATUS_PROCESSING, 'started_at' => now()->subMinutes(3), 'heartbeat_at' => now()->subMinutes(2)]);
        QueueRecovery::run();

        $song->refresh();
        $this->assertSame(Song::STATUS_FAILED, $song->status);
        $this->assertSame(QueueRecovery::SEPARATION_GAVE_UP, $song->error);
        $this->actingAs($song->user)->postJson("/songs/{$song->id}/retry")->assertOk()->assertJsonPath('song.status', 'pending');
    }

    public function test_a_separation_the_watchdog_failed_while_the_windows_were_closed_is_resumed(): void
    {
        $song = $this->song(['status' => Song::STATUS_FAILED, 'error' => QueueWatchdog::SEPARATION_INTERRUPTED, 'finished_at' => now()->subMinutes(10)]);
        $old = $this->song(['status' => Song::STATUS_FAILED, 'error' => QueueWatchdog::SEPARATION_INTERRUPTED, 'finished_at' => now()->subDays(3)]);
        $other = $this->song(['status' => Song::STATUS_FAILED, 'error' => 'RuntimeError: el modelo está dañado', 'finished_at' => now()]);

        QueueRecovery::run();

        $this->assertSame(Song::STATUS_PENDING, $song->fresh()->status);
        $this->assertSame(Song::STATUS_FAILED, $old->fresh()->status, 'las de hace días no se tocan');
        $this->assertSame(Song::STATUS_FAILED, $other->fresh()->status, 'otros errores no se reanudan');
        Queue::assertPushed(SeparateSong::class, 1);
    }

    public function test_a_separation_without_its_original_gets_a_clear_error(): void
    {
        $song = $this->song(['status' => Song::STATUS_PROCESSING, 'started_at' => now()->subMinutes(5), 'heartbeat_at' => now()->subMinutes(4)], withOriginal: false);

        QueueRecovery::run();

        $song->refresh();
        $this->assertSame(Song::STATUS_FAILED, $song->status);
        $this->assertStringContainsString('No se encuentra el archivo original', $song->error);
        Queue::assertNotPushed(SeparateSong::class);
    }

    public function test_running_jobs_are_left_alone(): void
    {
        $alive = $this->song(['status' => Song::STATUS_PROCESSING, 'started_at' => now()->subMinute(), 'heartbeat_at' => now()->subSeconds(2)]);
        $guitar = $this->separatedWithGuitar(['guitar_status' => Song::STATUS_PROCESSING]);
        Cache::put(SplitGuitars::beatKey($guitar->id), now()->timestamp, 600);

        $this->assertSame([], QueueRecovery::run());

        $this->assertSame(Song::STATUS_PROCESSING, $alive->fresh()->status);
        $this->assertSame(Song::STATUS_PROCESSING, $guitar->fresh()->guitar_status);
        Queue::assertNothingPushed();
    }

    public function test_pending_songs_whose_job_is_missing_or_reserved_by_a_dead_worker_are_requeued(): void
    {
        $missing = $this->song();
        $deadReservation = $this->song();
        $waiting = $this->song();
        DB::table('jobs')->insert([
            ['queue' => 'separation', 'payload' => $this->payload(SeparateSong::class, $deadReservation), 'attempts' => 1,
                'reserved_at' => now()->subMinutes(10)->getTimestamp(), 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()],
            ['queue' => 'separation', 'payload' => $this->payload(SeparateSong::class, $waiting), 'attempts' => 0,
                'reserved_at' => null, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()],
        ]);

        QueueRecovery::run();

        Queue::assertPushed(SeparateSong::class, 2);
        Queue::assertPushed(SeparateSong::class, fn ($job) => $job->song->is($missing));
        Queue::assertPushed(SeparateSong::class, fn ($job) => $job->song->is($deadReservation));
        $this->assertSame(1, DB::table('jobs')->count(), 'el trabajo reservado por el worker muerto se quita');
    }

    public function test_a_guitar_split_that_never_got_queued_is_queued(): void
    {
        $song = $this->separatedWithGuitar(['guitar_status' => null]);
        $noRequest = $this->separatedWithGuitar(['guitar_split' => null, 'guitar_status' => null]);

        QueueRecovery::run();

        $this->assertSame(Song::STATUS_PENDING, $song->fresh()->guitar_status);
        $this->assertNull($noRequest->fresh()->guitar_status);
        Queue::assertPushed(SplitGuitars::class, 1);
    }

    public function test_an_interrupted_guitar_split_is_resumed_or_gets_a_clear_error(): void
    {
        $song = $this->separatedWithGuitar(['guitar_status' => Song::STATUS_PROCESSING]);
        Storage::disk('audio')->put($song->directory().'/guitarras/guitar_lead.flac', 'a medias');
        $byWatchdog = $this->separatedWithGuitar(['guitar_status' => Song::STATUS_FAILED, 'guitar_error' => QueueWatchdog::GUITAR_INTERRUPTED]);
        $noGuitar = $this->separatedWithGuitar(['guitar_status' => Song::STATUS_PROCESSING]);
        $noGuitar->tracks()->where('stem', 'guitar')->delete();

        QueueRecovery::run();

        $this->assertSame(Song::STATUS_PENDING, $song->fresh()->guitar_status);
        $this->assertFalse(Storage::disk('audio')->exists($song->directory().'/guitarras'));
        $this->assertSame(Song::STATUS_PENDING, $byWatchdog->fresh()->guitar_status);
        $this->assertSame(Song::STATUS_FAILED, $noGuitar->fresh()->guitar_status);
        $this->assertStringContainsString('No se puede reanudar', $noGuitar->fresh()->guitar_error);
        Queue::assertPushed(SplitGuitars::class, 2);

        // Segunda interrupción de la misma: error claro, sin bucles.
        Song::whereKey($song->id)->update(['guitar_status' => Song::STATUS_PROCESSING]);
        QueueRecovery::run();
        $this->assertSame(Song::STATUS_FAILED, $song->fresh()->guitar_status);
        $this->assertSame(QueueRecovery::GUITAR_GAVE_UP, $song->fresh()->guitar_error);
    }

    public function test_chords_left_waiting_or_interrupted_are_launched(): void
    {
        $waiting = $this->song(['status' => Song::STATUS_READY, 'chords_status' => Song::CHORDS_WAITING]);
        $dead = $this->song(['status' => Song::STATUS_READY, 'chords_status' => Song::STATUS_PROCESSING,
            'chords_started_at' => now()->subMinutes(3), 'chords_heartbeat_at' => now()->subMinutes(2)]);
        $pending = $this->song(['status' => Song::STATUS_READY, 'chords_status' => Song::STATUS_PENDING]);
        $stillSeparating = $this->song(['status' => Song::STATUS_PENDING, 'chords_status' => Song::CHORDS_WAITING]);
        DB::table('jobs')->insert(['queue' => 'separation', 'payload' => $this->payload(SeparateSong::class, $stillSeparating), 'attempts' => 0,
            'reserved_at' => null, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);

        QueueRecovery::run();

        $this->assertSame(Song::STATUS_PENDING, $waiting->fresh()->chords_status);
        $this->assertSame(Song::STATUS_PENDING, $dead->fresh()->chords_status);
        $this->assertSame(Song::CHORDS_WAITING, $stillSeparating->fresh()->chords_status);
        Queue::assertPushed(AnalyzeChords::class, 3);
        Queue::assertPushed(AnalyzeChords::class, fn ($job) => $job->song->is($pending));
    }

    public function test_an_interrupted_download_is_resumed(): void
    {
        $song = $this->song(['status' => Song::STATUS_NONE, 'youtube_id' => 'dQw4w9WgXcQ', 'download_status' => Song::STATUS_PROCESSING,
            'download_heartbeat_at' => now()->subMinutes(3)], withOriginal: false);
        Storage::disk('audio')->put($song->directory().'/original.part', 'a medias');

        QueueRecovery::run();

        $this->assertSame(Song::STATUS_PENDING, $song->fresh()->download_status);
        $this->assertNull($song->fresh()->download_error);
        Queue::assertPushed(DownloadYoutube::class, 1);
    }

    public function test_the_command_reports_what_it_did(): void
    {
        $this->artisan('audio:recuperar')->expectsOutputToContain('ninguno')->assertSuccessful();

        $song = $this->deadSeparation();
        $this->artisan('audio:recuperar')->expectsOutputToContain("#{$song->id}")->assertSuccessful();
    }

    public function test_the_mixer_can_ask_for_the_status_of_one_song(): void
    {
        $song = $this->song(['status' => Song::STATUS_PROCESSING, 'started_at' => now(), 'heartbeat_at' => now()]);
        $this->song(['user_id' => $song->user_id]);
        Cache::put(SeparateSong::progressKey($song->id), 42, 60);

        $this->actingAs($song->user)->getJson("/songs/status?id={$song->id}")
            ->assertOk()->assertJsonCount(1, 'songs')
            ->assertJsonPath('songs.0.status', 'processing')->assertJsonPath('songs.0.progress', 42);
        $this->actingAs($song->user)->getJson('/songs/status')->assertOk()->assertJsonCount(2, 'songs');

        // Nunca devuelve canciones de otro usuario.
        $this->actingAs(User::factory()->create())->getJson("/songs/status?id={$song->id}")->assertOk()->assertJsonCount(0, 'songs');
    }

    public function test_workers_restart_themselves_when_the_code_changes(): void
    {
        WorkerCodeVersion::reset();
        Cache::forget('illuminate:queue:restart');
        $file = config_path('audio.php');
        $mtime = filemtime($file);

        try {
            WorkerCodeVersion::check(0); // huella al arrancar
            WorkerCodeVersion::check(0);
            $this->assertNull(Cache::get('illuminate:queue:restart'), 'sin cambios no se reinicia');

            touch($file, time() + 120); // "se actualizó el código"
            clearstatcache();
            WorkerCodeVersion::check(0);
            $this->assertNotNull(Cache::get('illuminate:queue:restart'), 'pide el reinicio de los workers');
        } finally {
            touch($file, $mtime);
            clearstatcache();
            WorkerCodeVersion::reset();
        }
    }

    /** Payload de la cola de base de datos igual al que genera Laravel. */
    private function payload(string $class, Song $song): string
    {
        return json_encode([
            'displayName' => $class,
            'data' => ['command' => serialize(new $class($song))],
        ]);
    }
}
