<?php

namespace Tests\Feature;

use App\Http\Resources\SongResource;
use App\Jobs\DownloadYoutube;
use App\Models\Song;
use App\Models\User;
use App\Models\YoutubeImport;
use App\Services\QueueRecovery;
use App\Services\YoutubeEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Fase B: importar una lista de YouTube como lote, con avance, pausa, reanudar y espera entre descargas. */
class YoutubePlaylistTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('audio');
        Queue::fake();
        $this->user = User::factory()->create();
        config(['audio.youtube.python' => PHP_BINARY, 'audio.youtube.script' => base_path('tests/Fixtures/fake_youtube.php')]);
    }

    /** Importa la lista falsa (aaaaaaaaaa1…n) y devuelve el lote. */
    private function importList(int $n = 4, array $extra = []): YoutubeImport
    {
        $videos = [];
        for ($i = 1; $i <= $n; $i++) {
            $videos[] = ['id' => 'aaaaaaaaa'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'title' => "Pista {$i}", 'duration' => 30];
        }
        $id = $this->actingAs($this->user)->postJson('/youtube/import', [
            'videos' => $videos, 'mode' => 'upload', 'chords' => false,
            'playlist' => ['id' => 'PL1234567890ab', 'title' => 'Mi lista de práctica'], ...$extra,
        ])->assertCreated()->json('import.id');

        return YoutubeImport::findOrFail($id);
    }

    public function test_importing_a_playlist_creates_a_batch_that_only_its_owner_sees(): void
    {
        Song::factory()->for($this->user)->create(['youtube_id' => 'aaaaaaaaa02']);

        $r = $this->actingAs($this->user)->postJson('/youtube/import', [
            'videos' => [['id' => 'aaaaaaaaa01'], ['id' => 'aaaaaaaaa02'], ['id' => 'aaaaaaaaa03']],
            'mode' => 'upload', 'chords' => false,
            'playlist' => ['id' => 'PL1234567890ab', 'title' => 'Mi lista de práctica'],
        ])->assertCreated()->assertJsonPath('created', 2)->assertJsonPath('skipped', 1)
            ->assertJsonPath('import.title', 'Mi lista de práctica')->assertJsonPath('import.paused', false);

        $batch = YoutubeImport::findOrFail($r->json('import.id'));
        $this->assertSame('PL1234567890ab', $batch->playlist_id);
        $this->assertSame(['aaaaaaaaa01', 'aaaaaaaaa03'], $batch->songs()->orderBy('id')->pluck('youtube_id')->all());
        Queue::assertPushedOn('descargas', DownloadYoutube::class);
        Queue::assertPushed(DownloadYoutube::class, 2);

        $this->actingAs($this->user)->get('/songs')->assertInertia(fn ($page) => $page
            ->has('youtubeImports', 1)->where('youtubeImports.0.title', 'Mi lista de práctica'));
        $this->assertSame($batch->id, SongResource::make($batch->songs()->first())->resolve()['youtube_import_id']);

        // Otro usuario: ni lo ve ni lo controla.
        $stranger = User::factory()->create();
        $this->actingAs($stranger)->get('/songs')->assertInertia(fn ($page) => $page->has('youtubeImports', 0));
        foreach (['pause', 'resume', 'cancel', 'dismiss'] as $action) {
            $this->actingAs($stranger)->postJson("/youtube/imports/{$batch->id}/{$action}")->assertForbidden();
        }

        // Un solo video suelto no crea lote.
        $this->actingAs($this->user)->postJson('/youtube/import', ['videos' => [['id' => 'bbbbbbbbbb1']], 'mode' => 'upload', 'chords' => false])
            ->assertCreated()->assertJsonPath('import', null);
    }

    public function test_the_limit_is_configurable_and_explained(): void
    {
        $this->assertSame(1000, (int) config('audio.youtube.max_batch'), 'el límite sube de 200 a 1000');
        config(['audio.youtube.max_batch' => 2]);
        $this->actingAs($this->user)->postJson('/youtube/import', [
            'videos' => [['id' => 'aaaaaaaaa01'], ['id' => 'aaaaaaaaa02'], ['id' => 'aaaaaaaaa03']], 'mode' => 'upload', 'chords' => false,
        ])->assertUnprocessable()->assertJsonPath('errors.videos.0', 'Se pueden importar como máximo 2 videos de una vez.');
    }

    public function test_pause_takes_pending_songs_out_of_the_queue_and_resume_brings_them_back_in_order(): void
    {
        $batch = $this->importList(4);
        [$first, $second, $third, $fourth] = $batch->songs()->orderBy('id')->get()->all();
        // La primera ya bajó y la segunda se está descargando.
        Song::whereKey($first->id)->update(['download_status' => Song::STATUS_READY]);
        Song::whereKey($second->id)->update(['download_status' => Song::STATUS_PROCESSING, 'download_heartbeat_at' => now()]);

        $this->actingAs($this->user)->postJson("/youtube/imports/{$batch->id}/pause")
            ->assertOk()->assertJsonPath('paused', 2)->assertJsonPath('import.paused', true);
        $this->assertSame(Song::STATUS_PROCESSING, $second->fresh()->download_status, 'la que se descarga termina');
        $this->assertSame([Song::DOWNLOAD_PAUSED, Song::DOWNLOAD_PAUSED], [$third->fresh()->download_status, $fourth->fresh()->download_status]);
        $this->assertFalse($third->fresh()->isDownloading());

        // El job que quedó en la cola no descarga una canción en pausa.
        (new DownloadYoutube($third))->handle(app(YoutubeEngine::class));
        $this->assertSame(Song::DOWNLOAD_PAUSED, $third->fresh()->download_status);
        Storage::disk('audio')->assertMissing($third->directory().'/original.flac');

        // La recuperación al arrancar el worker tampoco las vuelve a encolar.
        Queue::fake();
        QueueRecovery::run();
        Queue::assertNotPushed(DownloadYoutube::class, fn ($job) => in_array($job->song->id, [$third->id, $fourth->id], true));

        // Reanudar: vuelven a la cola, en su orden.
        Queue::fake();
        $this->actingAs($this->user)->postJson("/youtube/imports/{$batch->id}/resume")
            ->assertOk()->assertJsonPath('resumed', 2)->assertJsonPath('import.paused', false);
        $this->assertSame([Song::STATUS_PENDING, Song::STATUS_PENDING], [$third->fresh()->download_status, $fourth->fresh()->download_status]);
        $pushed = Queue::pushed(DownloadYoutube::class)->map(fn ($job) => $job->song->id)->all();
        $this->assertSame([$third->id, $fourth->id], $pushed);

        (new DownloadYoutube($third->fresh()))->handle(app(YoutubeEngine::class));
        $this->assertSame(Song::STATUS_READY, $third->fresh()->download_status);
    }

    public function test_cancel_pending_and_dismiss_the_summary(): void
    {
        $batch = $this->importList(3);
        [$first, $second, $third] = $batch->songs()->orderBy('id')->get()->all();
        Song::whereKey($first->id)->update(['download_status' => Song::STATUS_FAILED, 'download_error' => 'El video es privado.']);
        $this->actingAs($this->user)->postJson("/youtube/imports/{$batch->id}/pause")->assertOk();

        // Con descargas pendientes no se puede cerrar el resumen.
        $this->actingAs($this->user)->postJson("/youtube/imports/{$batch->id}/dismiss")->assertUnprocessable();

        // Una canción en pausa se puede cancelar sola.
        $this->actingAs($this->user)->postJson("/songs/{$second->id}/download/cancel")->assertOk()->assertJsonPath('song.download_status', 'canceled');

        $this->actingAs($this->user)->postJson("/youtube/imports/{$batch->id}/cancel")->assertOk()->assertJsonPath('canceled', 1);
        $this->assertSame(Song::STATUS_CANCELED, $third->fresh()->download_status);
        $this->assertSame(Song::STATUS_FAILED, $first->fresh()->download_status, 'las terminadas no cambian');

        $this->actingAs($this->user)->postJson("/youtube/imports/{$batch->id}/dismiss")->assertOk();
        $this->actingAs($this->user)->get('/songs')->assertInertia(fn ($page) => $page->has('youtubeImports', 0));
        $this->assertSame(3, $batch->songs()->count(), 'cerrar el resumen no borra canciones');
    }

    public function test_downloads_wait_a_few_seconds_after_the_previous_one(): void
    {
        config(['audio.youtube.delay' => 2]);
        $batch = $this->importList(2);
        [$first, $second] = $batch->songs()->orderBy('id')->get()->all();

        // La primera: no hubo descarga reciente, no espera.
        $t = microtime(true);
        (new DownloadYoutube($first))->handle(app(YoutubeEngine::class));
        $this->assertSame(Song::STATUS_READY, $first->fresh()->download_status);
        $this->assertLessThan(1.5, microtime(true) - $t);
        $this->assertNotNull(Cache::get(DownloadYoutube::LAST_DOWNLOAD_KEY));

        // La segunda espera los 2 s desde que terminó la primera.
        $t = microtime(true);
        (new DownloadYoutube($second))->handle(app(YoutubeEngine::class));
        $this->assertGreaterThanOrEqual(1.5, microtime(true) - $t);
        $this->assertSame(Song::STATUS_READY, $second->fresh()->download_status);
    }

    public function test_a_failed_download_does_not_stop_the_rest(): void
    {
        $batch = $this->importList(2);
        [$first, $second] = $batch->songs()->orderBy('id')->get()->all();
        Song::whereKey($first->id)->update(['youtube_id' => 'ROTO0000000']);

        (new DownloadYoutube($first->fresh()))->handle(app(YoutubeEngine::class));
        (new DownloadYoutube($second))->handle(app(YoutubeEngine::class));

        $this->assertSame(Song::STATUS_FAILED, $first->fresh()->download_status);
        $this->assertSame(Song::STATUS_READY, $second->fresh()->download_status);
    }
}
