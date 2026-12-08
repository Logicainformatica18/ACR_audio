<?php

namespace Tests\Feature;

use App\Jobs\DownloadYoutube;
use App\Jobs\DownloadYoutubeVideo;
use App\Models\Song;
use App\Models\User;
use App\Services\QueueRecovery;
use App\Services\YoutubeEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Video de YouTube (solo imagen) sincronizado en el mezclador: descarga, servicio, comando y recuperación. */
class YoutubeVideoTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('audio');
        Queue::fake();
        $this->user = User::factory()->create();
        config([
            'audio.youtube.python' => PHP_BINARY,
            'audio.youtube.script' => base_path('tests/Fixtures/fake_youtube.php'),
            'audio.youtube.video' => true,
            'audio.youtube.video_quality' => 720,
        ]);
    }

    private function youtubeSong(string $id = 'aaaaaaaaaa1', array $extra = []): Song
    {
        $song = Song::factory()->for($this->user)->create([
            'status' => Song::STATUS_NONE, 'youtube_id' => $id, 'source_url' => YoutubeEngine::watchUrl($id),
            'download_status' => Song::STATUS_READY, 'original_ext' => 'flac', ...$extra,
        ]);
        Storage::disk('audio')->put($song->originalPath(), 'audio');
        $song->tracks()->create(['stem' => 'original', 'file_name' => 'original.flac', 'size' => 5, 'position' => 100]);

        return $song;
    }

    public function test_after_the_audio_the_video_is_queued_unless_disabled(): void
    {
        $song = $this->youtubeSong(extra: ['download_status' => Song::STATUS_PENDING]);
        (new DownloadYoutube($song))->handle(app(YoutubeEngine::class));
        $this->assertSame(Song::STATUS_PENDING, $song->fresh()->video_status);
        Queue::assertPushedOn('descargas', DownloadYoutubeVideo::class, fn ($job) => $job->song->is($song));

        Queue::fake();
        config(['audio.youtube.video' => false]);
        $other = $this->youtubeSong('aaaaaaaaaa2', ['download_status' => Song::STATUS_PENDING]);
        (new DownloadYoutube($other))->handle(app(YoutubeEngine::class));
        $this->assertNull($other->fresh()->video_status);
        Queue::assertNotPushed(DownloadYoutubeVideo::class);
    }

    public function test_the_video_is_downloaded_served_with_ranges_and_only_to_its_owner(): void
    {
        $song = $this->youtubeSong();
        DownloadYoutubeVideo::enqueue($song);
        (new DownloadYoutubeVideo($song))->handle(app(YoutubeEngine::class));

        $song->refresh();
        $this->assertSame(Song::STATUS_READY, $song->video_status);
        $this->assertSame('video.mp4', $song->video_file);
        $this->assertSame(2048, $song->video_size);
        $this->assertSame(720, $song->video_height);
        Storage::disk('audio')->assertExists($song->directory().'/video.mp4');
        $this->assertSame('audio', Storage::disk('audio')->get($song->originalPath()), 'el audio no se toca');

        $this->actingAs($this->user)->get("/songs/{$song->id}")->assertInertia(fn ($page) => $page
            ->where('video.status', 'ready')->where('video.height', 720)->where('video.url', fn ($u) => str_contains($u, "/songs/{$song->id}/video")));

        $this->actingAs($this->user)->get("/songs/{$song->id}/video", ['Range' => 'bytes=0-99'])
            ->assertStatus(206)->assertHeader('Content-Type', 'video/mp4')->assertHeader('Content-Range', 'bytes 0-99/2048');
        $this->actingAs(User::factory()->create())->get("/songs/{$song->id}/video")->assertForbidden();
    }

    public function test_a_failed_video_does_not_touch_the_song_and_can_be_retried(): void
    {
        $song = $this->youtubeSong('SINVIDEO000');
        DownloadYoutubeVideo::enqueue($song);
        (new DownloadYoutubeVideo($song))->handle(app(YoutubeEngine::class));

        $song->refresh();
        $this->assertSame(Song::STATUS_FAILED, $song->video_status);
        $this->assertStringContainsString('no está disponible', $song->video_error);
        $this->assertSame(Song::STATUS_READY, $song->download_status, 'la canción sigue lista');
        Storage::disk('audio')->assertMissing($song->directory().'/video.mp4.part');

        Queue::fake();
        $this->actingAs(User::factory()->create())->postJson("/songs/{$song->id}/video")->assertForbidden();
        $this->actingAs($this->user)->postJson("/songs/{$song->id}/video")->assertOk()->assertJsonPath('video.status', 'pending');
        Queue::assertPushed(DownloadYoutubeVideo::class, 1);
        $this->actingAs($this->user)->postJson("/songs/{$song->id}/video")->assertUnprocessable(); // ya en cola
    }

    public function test_uploaded_songs_look_as_before(): void
    {
        $song = Song::factory()->for($this->user)->create(['status' => Song::STATUS_NONE]);
        Storage::disk('audio')->put($song->originalPath(), 'audio');
        $song->tracks()->create(['stem' => 'original', 'file_name' => 'original.mp3', 'size' => 5, 'position' => 100]);

        $this->actingAs($this->user)->get("/songs/{$song->id}")->assertOk()->assertInertia(fn ($page) => $page->where('video', null));
        $this->actingAs($this->user)->postJson("/songs/{$song->id}/video")->assertUnprocessable();
        $this->actingAs($this->user)->get("/songs/{$song->id}/video")->assertNotFound();
    }

    public function test_command_simulates_sizes_then_queues_only_the_missing_ones(): void
    {
        $a = $this->youtubeSong('aaaaaaaaaa1');
        $b = $this->youtubeSong('aaaaaaaaaa2');
        $done = $this->youtubeSong('aaaaaaaaaa3', ['video_status' => Song::STATUS_READY, 'video_file' => 'video.mp4']);
        Storage::disk('audio')->put($done->directory().'/video.mp4', 'v');
        Song::factory()->for($this->user)->create(['youtube_id' => 'aaaaaaaaaa4', 'download_status' => Song::STATUS_FAILED]); // sin audio

        $this->artisan('youtube:videos', ['--simular' => true])
            ->expectsOutputToContain('Total: 20,0 MB para 2 videos')->assertSuccessful();
        Queue::assertNothingPushed();
        $this->assertNull($a->fresh()->video_status);

        $this->artisan('youtube:videos')->expectsOutputToContain('2 videos en la cola de descargas (hasta 720p')->assertSuccessful();
        Queue::assertPushed(DownloadYoutubeVideo::class, 2);
        $this->assertSame([Song::STATUS_PENDING, Song::STATUS_PENDING], [$a->fresh()->video_status, $b->fresh()->video_status]);

        config(['audio.youtube.video' => false]);
        $this->artisan('youtube:videos')->assertFailed();
    }

    public function test_quality_setting_and_recovery(): void
    {
        foreach ([300 => 360, 480 => 480, 700 => 720, 720 => 720, 1000 => 1080, 4000 => 1080] as $set => $height) {
            config(['audio.youtube.video_quality' => $set]);
            $this->assertSame($height, DownloadYoutubeVideo::height());
        }

        // Se cerró el worker a mitad de un video: al arrancar se vuelve a encolar (una vez).
        config(['queue.default' => 'database']); // la recuperación mira la tabla jobs
        $song = $this->youtubeSong(extra: ['video_status' => Song::STATUS_PROCESSING]);
        QueueRecovery::run();
        $this->assertSame(Song::STATUS_PENDING, $song->fresh()->video_status);
        Queue::assertPushed(DownloadYoutubeVideo::class, 1);
        Song::whereKey($song->id)->update(['video_status' => Song::STATUS_PROCESSING]);
        QueueRecovery::run();
        $this->assertSame(Song::STATUS_FAILED, $song->fresh()->video_status);
    }
}
