/**
 * Reproducción continua entre canciones (carpeta o lista).
 *
 * Cada canción suena en su propio MixerEngine («deck») con SU mezcla guardada;
 * todos comparten la salida (output-bus.ts), así que durante el crossfade suenan
 * las dos a la vez y el limitador ve la suma.
 *
 * La siguiente se precarga unos segundos antes del final. Al cambiar, se abre su
 * página del mezclador, que ADOPTA el deck ya sonando (no vuelve a descargar ni
 * corta el audio), y el deck que termina se suelta al acabar su fundido.
 *
 * Aquí está la parte pura (ajustes, orden, mezcla heredada; con pruebas en
 * continuous.test.ts) y el estado que sobrevive al cambio de página.
 */

import { loadTrack, MixerEngine, type MixTrackState, type RegionKind, type Silence } from '@/lib/mixer/engine';

export interface PlaylistItem {
    id: number;
    title: string;
    duration: number | null;
    separated: boolean;
}

export type RepeatMode = 'off' | 'all' | 'one';

export interface ContinuousSettings {
    /** Al terminar una canción, empieza sola la siguiente. */
    enabled: boolean;
    shuffle: boolean;
    repeat: RepeatMode;
    /** Segundos de crossfade (0 = corte directo, sin hueco). */
    crossfade: number;
    /** La siguiente hereda mute/solo/volumen de esta (por tipo de pista). Si no, usa la suya. */
    keepMix: boolean;
}

export const CROSSFADE_MAX = 12;

export const DEFAULT_SETTINGS: ContinuousSettings = { enabled: false, shuffle: false, repeat: 'off', crossfade: 6, keepMix: false };

/** Segundos antes del crossfade en que se empieza a precargar la siguiente. */
export const PRELOAD_LEAD = 20;

/** Crossfade de los botones Anterior / Siguiente (más corto: es un salto a mano). */
export const MANUAL_CROSSFADE_MAX = 2;

const KEY = 'acr.mixer.continuous';

export function clampCrossfade(v: unknown): number {
    const n = Number(v);
    if (!Number.isFinite(n)) return DEFAULT_SETTINGS.crossfade;
    return Math.min(CROSSFADE_MAX, Math.max(0, Math.round(n * 2) / 2));
}

/** Ajustes guardados en este navegador (como la hoja de acordes). */
export function parseSettings(raw: string | null): ContinuousSettings {
    try {
        const v = JSON.parse(raw ?? '{}') as Partial<ContinuousSettings>;
        return {
            enabled: v.enabled === true,
            shuffle: v.shuffle === true,
            repeat: v.repeat === 'all' || v.repeat === 'one' ? v.repeat : 'off',
            crossfade: v.crossfade === undefined ? DEFAULT_SETTINGS.crossfade : clampCrossfade(v.crossfade),
            keepMix: v.keepMix === true,
        };
    } catch {
        return { ...DEFAULT_SETTINGS };
    }
}

export function readSettings(): ContinuousSettings {
    try {
        return parseSettings(window.localStorage.getItem(KEY));
    } catch {
        return { ...DEFAULT_SETTINGS };
    }
}

export function saveSettings(s: ContinuousSettings): void {
    try {
        window.localStorage.setItem(KEY, JSON.stringify(s));
    } catch {
        /* sin almacenamiento: solo dura esta visita */
    }
}

// ------------------------------------------------------------------ orden

/** Mezcla al azar (Fisher-Yates). `random` se puede fijar en las pruebas. */
export function shuffled(ids: number[], random: () => number = Math.random): number[] {
    const a = [...ids];
    for (let i = a.length - 1; i > 0; i--) {
        const j = Math.floor(random() * (i + 1));
        [a[i], a[j]] = [a[j], a[i]];
    }
    return a;
}

/**
 * Orden de reproducción. En aleatorio, la canción actual va primero y el resto
 * se baraja UNA vez (se recuerda mientras la lista no cambie, para que
 * «Anterior» vuelva a la que sonó antes).
 */
let shuffleMemo: { key: string; order: number[] } | null = null;

export function playOrder(ids: number[], shuffle: boolean, currentId: number, random?: () => number): number[] {
    if (!shuffle) return ids;
    const key = [...ids].sort((a, b) => a - b).join(',');
    if (shuffleMemo && shuffleMemo.key === key && shuffleMemo.order.includes(currentId)) return shuffleMemo.order;
    const rest = shuffled(
        ids.filter((id) => id !== currentId),
        random,
    );
    const order = ids.includes(currentId) ? [currentId, ...rest] : rest;
    shuffleMemo = { key, order };
    return order;
}

/** Olvida el orden aleatorio (al activar o desactivar el aleatorio). */
export function resetShuffle(): void {
    shuffleMemo = null;
}

/**
 * La canción siguiente (dir 1) o anterior (dir -1) en `order`.
 * repeat 'all' da la vuelta; 'one' repite la misma; 'off' termina (null).
 */
export function neighbor(order: number[], currentId: number, dir: 1 | -1, repeat: RepeatMode): number | null {
    if (!order.length) return null;
    if (repeat === 'one') return currentId;
    const i = order.indexOf(currentId);
    if (i < 0) return dir === 1 ? order[0] : null;
    const j = i + dir;
    if (j >= 0 && j < order.length) return order[j];
    if (repeat === 'all' && order.length > 1) return order[(j + order.length) % order.length];
    return null;
}

/**
 * «Reproducir todo» de una carpeta: activa la reproducción continua (en orden o
 * aleatoria) y elige la primera canción, que empezará sola al abrir el mezclador.
 * Devuelve su id (null si la carpeta no tiene canciones con audio).
 */
export function startPlayback(ids: number[], shuffle: boolean, random: () => number = Math.random): number | null {
    if (!ids.length) return null;
    const first = shuffle ? ids[Math.floor(random() * ids.length)] : ids[0];
    saveSettings({ ...readSettings(), enabled: true, shuffle });
    resetShuffle();
    requestAutoplay(first);
    return first;
}

// ------------------------------------------------------------------ mezcla

export interface DeckTrack {
    id: number;
    stem: string;
    original: boolean;
    url: string;
    size: number;
    volume: number;
    muted: boolean;
    solo: boolean;
    mode?: RegionKind;
    zones_off?: boolean;
    silences: { start: number; end: number; kind?: RegionKind }[];
}

/**
 * Mezcla de la siguiente canción. Por defecto, la SUYA (la guardada). Con
 * «mantener mi mezcla», copia volumen, mute y solo de las pistas del mismo tipo
 * (la guitarra solista con la guitarra solista); las que no existen aquí quedan
 * como estaban guardadas. Los silencios programados y las zonas activas nunca
 * se copian (son de cada canción), ni el modo ni el interruptor de las zonas.
 */
export function nextMix(
    target: Pick<DeckTrack, 'id' | 'stem' | 'volume' | 'muted' | 'solo' | 'mode' | 'zones_off'>[],
    from: { stem: string; volume: number; muted: boolean; solo: boolean }[] | null,
): MixTrackState[] {
    const byStem = new Map((from ?? []).map((t) => [t.stem, t]));
    return target.map((t) => {
        const src = from ? byStem.get(t.stem) : undefined;
        const own = {
            ...(t.mode ? { mode: t.mode } : {}),
            ...(t.zones_off ? { zonesOff: true } : {}),
        };
        return src
            ? { id: t.id, volume: src.volume, muted: src.muted, solo: src.solo, ...own }
            : { id: t.id, volume: t.volume, muted: t.muted, solo: t.solo, ...own };
    });
}

/** Pistas que se descargan al abrir: en una canción separada, el original queda fuera (oculto). */
export function initialTracks<T extends { original: boolean }>(tracks: T[]): T[] {
    const hasStems = tracks.some((t) => !t.original);
    return tracks.filter((t) => !(t.original && hasStems));
}

// ------------------------------------------------------------------ decks

export interface Deck {
    songId: number;
    title: string;
    engine: MixerEngine;
    /** Pistas descargadas, con su mezcla guardada. */
    tracks: DeckTrack[];
    silences: Silence[];
    /** Mezcla con la que suena (la guardada o la heredada). */
    mix: MixTrackState[];
    /** ¿Es heredada? Entonces la página la muestra en lugar de la guardada. */
    inherited: boolean;
    loadedIds: Set<number>;
    status: 'loading' | 'ready' | 'failed';
    error: string | null;
    ready: Promise<void>;
    abort: AbortController;
    /** Ya programado para sonar (crossfade en marcha o a punto). */
    scheduled: boolean;
}

let silenceKey = 1_000_000;

/**
 * Descarga y prepara la canción `songId` en un deck nuevo (sin sonar todavía),
 * con SU mezcla guardada. La heredada, si se pidió, se aplica al empezar a
 * sonar (applyMix), para usar la mezcla de ese momento.
 */
export function preloadDeck(songId: number, masterVolume: number): Deck {
    const engine = new MixerEngine(masterVolume);
    const abort = new AbortController();
    const deck: Deck = {
        songId,
        title: '',
        engine,
        tracks: [],
        silences: [],
        mix: [],
        inherited: false,
        loadedIds: new Set(),
        status: 'loading',
        error: null,
        ready: Promise.resolve(),
        abort,
        scheduled: false,
    };
    deck.ready = (async () => {
        try {
            const res = await fetch(route('songs.mixer.data', songId), {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                signal: abort.signal,
            });
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const data = (await res.json()) as { song: { title: string }; tracks: DeckTrack[]; end?: { at: number | null; fade: number } };
            deck.title = data.song.title;
            const tracks = initialTracks(data.tracks);
            const buffers = new Map<number, AudioBuffer>();
            const queue = [...tracks];
            const worker = async () => {
                for (let t = queue.shift(); t; t = queue.shift()) {
                    buffers.set(t.id, await loadTrack(engine.ctx, t.url, () => {}, abort.signal));
                }
            };
            await Promise.all([worker(), worker()]);
            for (const t of tracks) engine.addTrack(t.id, buffers.get(t.id)!);
            // Corte del final de ESA canción (es suyo, como sus silencios).
            if (data.end?.at) engine.setEnd({ at: data.end.at, fade: data.end.fade });
            deck.tracks = tracks;
            deck.loadedIds = new Set(tracks.map((t) => t.id));
            deck.silences = tracks.flatMap((t) =>
                t.silences.map((s) => ({ key: silenceKey++, trackId: t.id, start: s.start, end: s.end, kind: s.kind })),
            );
            applyMix(deck, null);
            deck.status = 'ready';
        } catch (e) {
            deck.status = 'failed';
            deck.error = e instanceof Error ? e.message : String(e);
        }
    })();
    return deck;
}

/** Pone la mezcla del deck: la suya (from = null) o la heredada de `from`. */
export function applyMix(deck: Deck, from: { stem: string; volume: number; muted: boolean; solo: boolean }[] | null): void {
    deck.mix = nextMix(deck.tracks, from);
    deck.inherited = from !== null;
    deck.engine.setMix(deck.mix, deck.silences);
}

export function dropDeck(deck: Deck | null): void {
    if (!deck) return;
    deck.abort.abort();
    deck.engine.destroy();
}

// ------------------------------------------------------------------ traspaso entre páginas

/** Deck que la página de la siguiente canción debe adoptar (ya sonando o listo). */
let handoff: Deck | null = null;
/** Canción que debe empezar a sonar sola al abrir su página (salto sin precarga). */
let autoplayId: number | null = null;
/** Decks que terminan su fundido y se sueltan solos. */
const retiring = new Set<MixerEngine>();

export function handOff(deck: Deck): void {
    if (handoff && handoff !== deck) dropDeck(handoff);
    handoff = deck;
}

let adopted: Deck | null = null;

/**
 * La página de `songId` toma el deck preparado para ella (si lo hay). Se puede
 * llamar varias veces al montar la página: devuelve el mismo deck.
 */
export function adopt(songId: number): Deck | null {
    if (adopted && adopted.songId === songId && !handoff) return adopted;
    const d = handoff && handoff.songId === songId && handoff.status === 'ready' ? handoff : null;
    if (handoff && !d) dropDeck(handoff);
    handoff = null;
    adopted = d;
    return d;
}

/** Recupera un deck entregado que aún no se adoptó (se canceló el cambio). */
export function takeBack(deck: Deck): void {
    if (handoff === deck) handoff = null;
}

export function requestAutoplay(songId: number): void {
    autoplayId = songId;
}

export function takeAutoplay(songId: number): boolean {
    const yes = autoplayId === songId;
    autoplayId = null;
    return yes;
}

/** Suelta `engine` cuando llegue `at` (reloj del AudioContext): termina su fundido y se libera. */
export function retire(engine: MixerEngine, at: number): void {
    retiring.add(engine);
    const ms = Math.max(0, (at - engine.ctx.currentTime) * 1000) + 300;
    window.setTimeout(() => {
        if (retiring.delete(engine)) engine.destroy();
    }, ms);
}

/** Ya no se suelta (se canceló el cambio antes de empezar). */
export function unretire(engine: MixerEngine): void {
    retiring.delete(engine);
}

export function isRetiring(engine: MixerEngine): boolean {
    return retiring.has(engine);
}

/** Corta ya los decks que se estaban despidiendo (al pausar durante un crossfade). */
export function stopRetiring(): void {
    for (const e of retiring) e.destroy();
    retiring.clear();
}
