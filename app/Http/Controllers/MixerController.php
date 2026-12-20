<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveMixerRequest;
use App\Http\Resources\SongResource;
use App\Jobs\DownloadYoutubeVideo;
use App\Models\ScheduledSilence;
use App\Models\Song;
use App\Models\Track;
use App\Services\PitchEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MixerController extends Controller
{
    /** Página del mezclador con las pistas, sus ajustes y silencios guardados. */
    public function show(Request $request, Song $song): Response|RedirectResponse
    {
        $this->authorize('view', $song);

        if (! $song->hasAudio()) {
            return to_route('songs.index')->with('error', 'Esa canción todavía se está descargando de YouTube (o la descarga falló).');
        }

        // Se abre siempre: si no está separada (o aún se está separando), con
        // la pista "Original"; si está separada, con sus pistas y además el
        // original (oculto por defecto, para comparar).
        $prefs = $request->user()->preferences();

        return Inertia::render('songs/mixer', [
            'song' => SongResource::make($song)->resolve(),
            'tracks' => self::tracksPayload($song),
            'end' => self::endPayload($song),
            // Afinación detectada y cambio de tono (las URLs de las pistas ya apuntan a la versión que suena).
            'pitch' => $song->pitchState(),
            // Reproducción continua: las canciones de la misma carpeta, en el orden de la lista.
            'playlist' => self::playlist($song),
            // Video de YouTube (solo imagen) sincronizado; null si la canción se subió como archivo.
            'video' => self::videoPayload($song),
            'preferences' => [
                'master_volume' => $prefs->master_volume,
                'keyboard_shortcuts' => $prefs->keyboard_shortcuts,
            ],
            // Acordes guardados: salen de la BD al instante, sin volver a analizar.
            ...ChordController::payload($song),
            // Mezclas guardadas y archivos exportados de esta canción.
            'mixes' => $song->mixes()->get()->map(fn ($m) => $m->toClient())->values(),
            'exports' => $song->exports()->with('song')->get()->map(fn ($e) => $e->toClient())->values(),
            // Guitarra solista / rítmica: estado, si se puede pedir y con qué opción.
            'guitar' => [
                'state' => $song->guitarState(),
                'can_split' => $song->canSplitGuitars(),
                'modes' => GuitarController::modes(),
                'default_mode' => $prefs->effectiveGuitarSplit() ?? 'becruily',
            ],
        ]);
    }

    /**
     * Pistas de la canción con su mezcla guardada (volumen, mute, solo y
     * silencios). Si no está separada, solo la pista "Original".
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * URL del audio de una pista: la transpuesta si la canción tiene un cambio
     * de tono activo y esa pista lo tiene (?tono=versión), si no la original.
     */
    public static function trackUrl(Song $song, Track $track): string
    {
        $version = PitchEngine::trackFile($song, $track, $song->pitch_version) ? $song->pitch_version : null;

        return route('songs.tracks.audio', $version ? [$song, $track, 'tono' => $version] : [$song, $track]);
    }

    /** @return array<int, string> id de pista => URL */
    public static function trackUrls(Song $song): array
    {
        return $song->tracks()->get()->mapWithKeys(fn (Track $t) => [$t->id => self::trackUrl($song, $t)])->all();
    }

    public static function tracksPayload(Song $song): array
    {
        $song->loadMissing(['tracks.setting', 'tracks.silences']);
        $tracks = $song->tracks->filter(fn (Track $t) => $t->isOriginal() || $song->isSeparated());

        return $tracks->map(fn (Track $track) => [
            'id' => $track->id,
            'stem' => $track->stem,
            'original' => $track->isOriginal(),
            'label' => $track->label(),
            'default_label' => $track->defaultLabel(),
            'color' => $track->color(),
            'size' => $track->size,
            'url' => self::trackUrl($song, $track),
            'peaks' => $track->peaks, // forma de onda precalculada (base64) o null
            'volume' => $track->setting?->volume ?? 1.0,
            'muted' => (bool) ($track->setting?->muted ?? false),
            'solo' => (bool) ($track->setting?->solo ?? false),
            'mode' => $track->setting?->region_mode ?? ScheduledSilence::KIND_SILENCE,
            'zones_off' => (bool) ($track->setting?->zones_off ?? false),
            'silences' => $track->silences->map(fn ($s) => [
                'kind' => $s->kind ?? ScheduledSilence::KIND_SILENCE,
                'start' => $s->start_seconds,
                'end' => $s->end_seconds,
            ])->values(),
        ])->values()->all();
    }

    /**
     * Canciones de la misma carpeta (o "sin carpeta") que ya tienen audio, en
     * el mismo orden que la lista de canciones. Solo las del dueño.
     *
     * @return array<int, array{id: int, title: string, duration: ?float, separated: bool}>
     */
    public static function playlist(Song $song): array
    {
        $user = $song->user;
        $query = Song::ownedBy($user)
            ->where(fn ($q) => $song->folder_id ? $q->where('folder_id', $song->folder_id) : $q->whereNull('folder_id'))
            ->where(fn ($q) => $q->whereNull('download_status')->orWhere('download_status', Song::STATUS_READY));
        match ($user->preferences()->songs_sort) {
            'title' => $query->orderBy('title'),
            'status' => $query->orderByRaw("CASE status WHEN 'processing' THEN 0 WHEN 'pending' THEN 1 WHEN 'failed' THEN 2 WHEN 'canceled' THEN 2 ELSE 3 END")->latest(),
            default => $query->latest(),
        };

        return $query->orderByDesc('id')->get(['id', 'title', 'duration', 'status'])->map(fn (Song $s) => [
            'id' => $s->id,
            'title' => $s->title,
            'duration' => $s->duration !== null ? (float) $s->duration : null,
            'separated' => $s->status === Song::STATUS_READY,
        ])->all();
    }

    /** @return array{status: ?string, url: ?string, height: ?int, error: ?string, enabled: bool}|null */
    public static function videoPayload(Song $song): ?array
    {
        if (! $song->youtube_id) {
            return null;
        }
        $path = $song->videoPath();
        $ready = $path && Storage::disk('audio')->exists($path);

        return [
            'status' => $ready ? Song::STATUS_READY : ($song->video_status === Song::STATUS_READY ? null : $song->video_status),
            'url' => $ready ? route('songs.video', $song).'?v='.($song->video_size ?? 0) : null,
            'height' => $song->video_height,
            'error' => $song->video_error,
            'enabled' => (bool) config('audio.youtube.video'),
        ];
    }

    /**
     * Sirve el video (solo imagen). BinaryFileResponse atiende Range, así el
     * navegador puede saltar a cualquier punto sin descargarlo entero.
     */
    public function video(Song $song): BinaryFileResponse
    {
        $this->authorize('view', $song);
        $path = $song->videoPath();
        $disk = Storage::disk('audio');
        abort_unless($path && $disk->exists($path), 404);

        return response()->file($disk->path($path), [
            'Content-Type' => str_ends_with($path, '.webm') ? 'video/webm' : 'video/mp4',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Descarga (o reintenta) el video de una canción de YouTube. */
    public function requestVideo(Song $song): JsonResponse
    {
        $this->authorize('update', $song);
        if (! config('audio.youtube.video')) {
            return response()->json(['message' => 'La descarga de videos está desactivada (YOUTUBE_VIDEO=off en el .env).'], 422);
        }
        if (! $song->youtube_id || ! $song->hasAudio()) {
            return response()->json(['message' => 'Esta canción no viene de YouTube (o aún se descarga su audio).'], 422);
        }
        if (in_array($song->video_status, [Song::STATUS_PENDING, Song::STATUS_PROCESSING], true)) {
            return response()->json(['message' => 'El video ya está en la cola de descargas.'], 422);
        }
        if ($song->video_status === Song::STATUS_READY) {
            Song::whereKey($song->id)->update(['video_status' => null]); // el archivo no está: se vuelve a bajar
        }
        DownloadYoutubeVideo::enqueue($song->fresh());

        return response()->json(['video' => self::videoPayload($song->fresh())]);
    }

    /** Datos de una canción para precargarla (reproducción continua), sin abrir su página. */
    public function data(Song $song): JsonResponse
    {
        $this->authorize('view', $song);
        if (! $song->hasAudio()) {
            return response()->json(['message' => 'Esa canción todavía no tiene audio.'], 422);
        }

        return response()->json([
            'song' => ['id' => $song->id, 'title' => $song->title, 'duration' => $song->duration !== null ? (float) $song->duration : null],
            'tracks' => self::tracksPayload($song),
            'end' => self::endPayload($song),
        ]);
    }

    /**
     * Corte del final de la canción (todas las pistas a la vez): dónde termina
     * y cuántos segundos dura el fundido de salida. at = null: suena completa.
     *
     * @return array{at: ?float, fade: float}
     */
    public static function endPayload(Song $song): array
    {
        return ['at' => $song->end_cut, 'fade' => $song->end_fade ?? 4.0];
    }

    /**
     * Sirve el archivo de una pista. BinaryFileResponse atiende peticiones
     * parciales (cabecera Range -> 206 Partial Content) y nunca carga el
     * archivo entero en memoria.
     */
    public function audio(Request $request, Song $song, Track $track): BinaryFileResponse
    {
        $this->authorize('view', $song);
        abort_unless($track->song_id === $song->id, 404);

        $disk = Storage::disk('audio');
        $path = $track->path(); // {user}/{song}/stems/{stem}.flac (solo ids y nombres del servidor)
        // ?tono=+2st_440_… -> la pista transpuesta (el nombre se valida con un patrón fijo).
        if ($request->filled('tono')) {
            $path = PitchEngine::trackFile($song, $track, (string) $request->query('tono')) ?? abort(404);
        }
        abort_unless($disk->exists($path), 404);

        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'flac' => 'audio/flac',
            'wav' => 'audio/wav',
            'mp3' => 'audio/mpeg',
            'ogg' => 'audio/ogg',
            'm4a' => 'audio/mp4',
            default => 'application/octet-stream',
        };

        $headers = [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ];

        // ?download=1 -> descarga con un nombre legible: "Mi canción - Voz.flac".
        // El título solo se usa en la cabecera (saneado por Symfony), nunca en la ruta del archivo.
        if ($request->boolean('download')) {
            $ext = pathinfo($path, PATHINFO_EXTENSION);
            $name = self::downloadName($song->title, $track->label(), $ext);

            return response()->download($disk->path($path), $name, $headers);
        }

        return response()->file($disk->path($path), $headers);
    }

    /**
     * Renombra una pista ("Guitarra" → "Guitarra Satriani"). Su tipo (stem)
     * no cambia. Un nombre vacío vuelve al nombre de su tipo.
     */
    public function renameTrack(Request $request, Song $song, Track $track): JsonResponse
    {
        $this->authorize('update', $song);
        abort_unless($track->song_id === $song->id, 404);

        $data = $request->validate(['label' => ['nullable', 'string', 'max:100']]);
        $label = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]+/u', '', (string) ($data['label'] ?? '')) ?? '') ?? '');
        $track->update(['label' => $label === '' || $label === $track->defaultLabel() ? null : $label]);

        return response()->json(['label' => $track->label(), 'default_label' => $track->defaultLabel()]);
    }

    /** Descarga el archivo original de la canción como "Título.ext" (menú contextual de la lista). */
    public function downloadOriginal(Song $song): BinaryFileResponse
    {
        $this->authorize('view', $song);
        $disk = Storage::disk('audio');
        abort_unless($disk->exists($song->originalPath()), 404);

        return response()->download($disk->path($song->originalPath()), self::downloadName($song->title, '', $song->original_ext));
    }

    /** Nombre de descarga sin caracteres prohibidos en Windows. */
    public static function downloadName(string $title, string $label, string $ext): string
    {
        $base = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', '', $label === '' ? $title : "{$title} - {$label}") ?? 'pista';
        $base = trim(preg_replace('/\s+/u', ' ', $base) ?? '', ' .');

        return ($base === '' ? 'pista' : Str::limit($base, 150, '')).'.'.$ext;
    }

    /** Guardado automático: reemplaza ajustes de pista, silencios y volumen general. */
    public function save(SaveMixerRequest $request, Song $song): JsonResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($request, $song, $data) {
            $tracks = $song->tracks()->get()->keyBy('id');

            foreach ($data['tracks'] as $t) {
                $tracks[$t['id']]->setting()->updateOrCreate([], [
                    'volume' => round((float) $t['volume'], 3),
                    'muted' => (bool) $t['muted'],
                    'solo' => (bool) $t['solo'],
                    'region_mode' => $t['mode'] ?? ScheduledSilence::KIND_SILENCE,
                    'zones_off' => (bool) ($t['zones_off'] ?? false),
                ]);
            }

            // Silencios y zonas activas se reemplazan completos: es el estado que ve el usuario.
            ScheduledSilence::whereIn('track_id', $tracks->keys())->delete();
            foreach ($data['silences'] as $s) {
                $tracks[$s['track_id']]->silences()->create([
                    'kind' => $s['kind'] ?? ScheduledSilence::KIND_SILENCE,
                    'start_seconds' => round((float) $s['start'], 3),
                    'end_seconds' => round((float) $s['end'], 3),
                ]);
            }

            if (array_key_exists('end', $data)) {
                $song->forceFill([
                    'end_cut' => $data['end']['at'] === null ? null : round((float) $data['end']['at'], 3),
                    'end_fade' => round((float) $data['end']['fade'], 2),
                ])->save();
            }

            if (array_key_exists('master_volume', $data)) {
                $request->user()->preferences()->update(['master_volume' => round((float) $data['master_volume'], 3)]);
            }
        });

        return response()->json(['saved_at' => now()->toIso8601String()]);
    }
}
