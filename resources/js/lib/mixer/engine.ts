/**
 * Motor de audio del mezclador (Web Audio API).
 * Basado en referencias/mezclador.html: todas las pistas suenan sincronizadas
 * desde un mismo AudioContext; cada una tiene su GainNode, y los silencios
 * programados se aplican con rampas de ganancia agendadas en el tiempo.
 */

import { needsLimiter } from '@/lib/mixer/limiter';
import { outputBus, type BusClient, type OutputBus } from '@/lib/mixer/output-bus';
import { PitchStage } from '@/lib/mixer/pitch-shift';

export interface MixTrackState {
    id: number;
    volume: number; // 0 a 1 (100 %); hasta MAX_VOLUME (+12 dB) con el limitador
    muted: boolean;
    solo: boolean;
    /** Qué crea el arrastre sobre la pista (no cambia lo que suena). */
    mode?: RegionKind;
    /** Zonas activas apagadas temporalmente: la pista suena completa (salvo sus silencios). */
    zonesOff?: boolean;
}

/** silence: la pista no suena en el tramo. zone (zona activa): la pista solo suena dentro de sus zonas. */
export type RegionKind = 'silence' | 'zone';

export interface Silence {
    key: number; // identificador local (no viene de la BD)
    trackId: number;
    start: number; // segundos
    end: number;
    /** Sin indicar = silencio (así eran todos antes de las zonas activas). */
    kind?: RegionKind;
}

export const isZone = (s: { kind?: RegionKind }) => s.kind === 'zone';

interface EngineTrack {
    id: number;
    buffer: AudioBuffer;
    gain: GainNode;
    src: AudioBufferSourceNode | null;
}

/**
 * Constante de tiempo (s) de los fundidos de los silencios programados: la
 * ganancia llega al ~95 % en 3·τ ≈ 18 ms. La usan el reproductor y la
 * exportación, para que la mezcla exportada suene igual (sin chasquidos).
 */
export const SILENCE_TAU = 0.006;

/** ¿Suena esta pista según mute/solo? */
export function isAudible(t: MixTrackState, anySolo: boolean): boolean {
    return anySolo ? t.solo && !t.muted : !t.muted;
}

type Range = { start: number; end: number };

/** Une tramos solapados: [[1,3],[2,5]] -> [[1,5]] */
export function mergeRanges(ranges: Range[]): Range[] {
    const list = ranges.map((s) => ({ start: s.start, end: s.end })).sort((a, b) => a.start - b.start);
    const out: Range[] = [];
    for (const r of list) {
        const last = out[out.length - 1];
        if (last && r.start <= last.end) last.end = Math.max(last.end, r.end);
        else out.push({ ...r });
    }
    return out;
}

type Region = Pick<Silence, 'trackId' | 'start' | 'end' | 'kind'>;

/** Silencios (no zonas) de una pista, unidos: [[1,3],[2,5]] -> [[1,5]] */
export function mergedSilences(silences: Region[], trackId: number): Range[] {
    return mergeRanges(silences.filter((s) => s.trackId === trackId && !isZone(s)));
}

/** Zonas activas de una pista, unidas. */
export function mergedZones(silences: Region[], trackId: number): Range[] {
    return mergeRanges(silences.filter((s) => s.trackId === trackId && isZone(s)));
}

/**
 * Tramos en que la pista NO suena: sus silencios más todo lo que queda fuera
 * de sus zonas activas (de 0 a `duration`). Sin zonas, o con las zonas
 * apagadas, solo los silencios: la pista nunca se silencia entera por no
 * tener zonas. Un silencio dentro de una zona gana (sigue en la lista).
 * Lo usan el reproductor y la exportación, para que suenen igual.
 */
export function effectiveSilences(silences: Region[], trackId: number, duration: number, zonesOff = false): Range[] {
    const own = mergedSilences(silences, trackId);
    const zones = zonesOff ? [] : mergedZones(silences, trackId);
    if (!zones.length) return own;
    const end = Math.max(duration, zones[zones.length - 1].end);
    const outside: Range[] = [];
    let cursor = 0;
    for (const z of zones) {
        if (z.start > cursor) outside.push({ start: cursor, end: z.start });
        cursor = Math.max(cursor, z.end);
    }
    if (end > cursor) outside.push({ start: cursor, end });
    return mergeRanges([...own, ...outside]);
}

/** Envolvente de amplitud (máximos por columna) para dibujar la onda. */
export function computeEnvelope(buf: AudioBuffer, total: number, columns = 4000): Float32Array {
    const env = new Float32Array(columns);
    const chs: Float32Array[] = [];
    for (let c = 0; c < Math.min(2, buf.numberOfChannels); c++) chs.push(buf.getChannelData(c));
    const perCol = (total * buf.sampleRate) / columns;
    for (let i = 0; i < columns; i++) {
        const a = Math.floor(i * perCol);
        const b = Math.min(buf.length, Math.floor((i + 1) * perCol));
        if (a >= buf.length) break;
        const stride = Math.max(1, Math.floor((b - a) / 256));
        let m = 0;
        for (const d of chs)
            for (let j = a; j < b; j += stride) {
                const v = Math.abs(d[j]);
                if (v > m) m = v;
            }
        env[i] = m;
    }
    return env;
}

/** Nivel por debajo del cual se considera silencio al buscar dónde empieza y termina la música. */
export const MUSIC_THRESHOLD_DB = -45;

/** Lo que se recorta como máximo al principio (una intro muy suave no se salta entera). */
export const MAX_LEAD_TRIM = 15;

/**
 * Primera y última muestra por encima de `threshold` (amplitud lineal) en los
 * canales dados, en segundos. null si todo está por debajo (pista en silencio).
 */
export function soundBounds(channels: Float32Array[], sampleRate: number, threshold: number): { start: number; end: number } | null {
    const n = channels[0]?.length ?? 0;
    let first = -1;
    for (let i = 0; i < n && first < 0; i++) for (const x of channels) if (Math.abs(x[i]) > threshold) first = i;
    if (first < 0) return null;
    let last = first;
    for (let i = n - 1; i > first; i--) {
        let loud = false;
        for (const x of channels) if (Math.abs(x[i]) > threshold) loud = true;
        if (loud) {
            last = i;
            break;
        }
    }
    return { start: first / sampleRate, end: (last + 1) / sampleRate };
}

/** Corte del final: la canción (todas las pistas) termina en `at`, bajando durante los últimos `fade` s. */
export interface EndCut {
    at: number;
    fade: number;
}

/**
 * Fundido de salida del corte del final (igual potencia, como el crossfade),
 * de la fracción `from` a la `to` (0 = arriba, 1 = en silencio): sirve para
 * retomarlo a mitad al reproducir o saltar dentro del fundido, o para exportar
 * un tramo que termina a mitad del fundido.
 */
export function fadeOutCurve(from = 0, to = 1, points = 256): Float32Array {
    const c = new Float32Array(points);
    for (let i = 0; i < points; i++) {
        const x = from + ((to - from) * i) / (points - 1);
        c[i] = Math.cos((x * Math.PI) / 2);
    }
    return c;
}

/**
 * Dónde termina la canción con el corte: el corte (si está antes del final
 * real) o el final real. Sin corte o con un corte fuera de rango, el final real.
 */
export function cutEnd(duration: number, cut: EndCut | null | undefined): number {
    return cut && cut.at > 0 ? Math.min(cut.at, duration || cut.at) : duration;
}

/** Curva de un fundido de igual potencia (sin bajón de volumen a mitad del crossfade). */
export function equalPowerCurve(kind: 'in' | 'out', points = 256): Float32Array {
    const c = new Float32Array(points);
    for (let i = 0; i < points; i++) {
        const x = i / (points - 1);
        c[i] = kind === 'in' ? Math.sin((x * Math.PI) / 2) : Math.cos((x * Math.PI) / 2);
    }
    return c;
}

export class MixerEngine implements BusClient {
    readonly ctx: AudioContext;
    /** Salida compartida (volumen general y limitador): la misma para todas las canciones. */
    private bus: OutputBus;
    /** Fundido propio de esta canción (crossfade) antes de entrar al bus. */
    private out: GainNode;
    /** Fundido de salida del corte del final (toda la canción, antes de `out`). */
    private tail: GainNode;
    /** Cambio de tono de la canción completa (SoundTouch), entre `out` y el bus. */
    private pitchStage: PitchStage;
    private cut: EndCut | null = null;
    /** ¿Alguna pista pasa de 0 dB? Entonces el limitador del bus actúa. */
    boosted = false;
    private tracks = new Map<number, EngineTrack>();
    duration = 0;
    playing = false;
    private offset = 0; // posición (s) cuando está pausado
    private startAt = 0; // ctx.currentTime en que empezó a sonar desde "offset"
    private state: MixTrackState[] = [];
    private silences: Silence[] = [];
    /** Se llama cuando la reproducción llega al final. */
    onEnded: (() => void) | null = null;
    private endTimer = 0;

    constructor(masterVolume: number) {
        this.bus = outputBus();
        this.ctx = this.bus.ctx;
        this.out = this.ctx.createGain();
        this.pitchStage = new PitchStage(this.ctx, this.out, this.bus.input);
        this.tail = this.ctx.createGain();
        this.tail.connect(this.out);
        this.bus.setMaster(masterVolume);
        this.bus.add(this);
    }

    addTrack(id: number, buffer: AudioBuffer): void {
        const gain = this.ctx.createGain();
        gain.connect(this.tail);
        this.tracks.set(id, { id, buffer, gain, src: null });
        this.duration = Math.max(this.duration, buffer.duration);
    }

    /**
     * Cambia el tono de toda la canción en tiempo real, sin cambiar la velocidad
     * (−12 a +12 semitonos y ±50 cents). `armed`: el panel de tono está abierto
     * (el efecto queda listo para mover los controles sin cortes).
     * Devuelve un error si el navegador no lo permite.
     */
    async setPitch(semitones: number, cents: number, armed = false): Promise<string | null> {
        await this.pitchStage.set(semitones, cents, armed, this.playing);
        return this.pitchStage.error;
    }

    /** Retardo del audio que se oye por el cambio de tono (para sincronizar el video). */
    get pitchLatency(): number {
        return this.pitchStage.latency;
    }

    /** Segundos del fundido de salida del corte (0 sin corte). */
    get fadeLength(): number {
        return this.cut?.fade ?? 0;
    }

    /** Donde termina la canción: el corte del final o, sin corte, el final del audio. */
    get end(): number {
        return cutEnd(this.duration, this.cut);
    }

    /**
     * Corte del final para todas las pistas a la vez (null = suena completa).
     * Mientras suena, solo reprograma el fundido y el final: no corta el audio.
     */
    setEnd(cut: EndCut | null): void {
        const next = cut && cut.at > 0 ? { at: cut.at, fade: Math.max(0, cut.fade) } : null;
        if (next?.at === this.cut?.at && next?.fade === this.cut?.fade) return;
        this.cut = next;
        if (this.playing) {
            this.scheduleTail();
            this.scheduleEnd();
        }
    }

    /** Posición actual en segundos. */
    now(): number {
        if (!this.playing) return this.offset;
        return Math.min(this.end, Math.max(0, this.offset + Math.max(0, this.ctx.currentTime - this.startAt)));
    }

    setMaster(v: number): void {
        this.bus.setMaster(v);
    }

    /** Actualiza mute/solo/volumen y silencios y reprograma las ganancias. */
    setMix(state: MixTrackState[], silences: Silence[]): void {
        this.state = state;
        this.silences = silences;
        this.boosted = needsLimiter(state.map((t) => t.volume));
        this.bus.refresh();
        this.scheduleGains();
    }

    /** Mezcla actual (la que suena). */
    mixState(): MixTrackState[] {
        return this.state;
    }

    /**
     * Empieza a sonar. `at` (reloj del AudioContext) programa el inicio exacto,
     * para encadenar canciones sin hueco; `from` es la posición de inicio (s).
     */
    async play(at?: number, from?: number): Promise<void> {
        if (!this.tracks.size) return;
        await this.ctx.resume();
        if (from !== undefined) this.offset = Math.min(this.end, Math.max(0, from));
        if (this.offset >= this.end - 0.05) this.offset = 0;
        const when = at !== undefined ? Math.max(at, this.ctx.currentTime + 0.01) : this.ctx.currentTime + 0.06;
        this.pitchStage.restart(); // SoundTouch vacío: no suena nada del punto anterior
        for (const t of this.tracks.values()) {
            if (this.offset < t.buffer.duration) {
                const src = this.ctx.createBufferSource();
                src.buffer = t.buffer;
                src.connect(t.gain);
                src.start(when, this.offset);
                t.src = src;
            }
        }
        this.startAt = when;
        this.playing = true;
        this.bus.refresh();
        this.scheduleGains();
        this.scheduleTail();
        this.scheduleEnd();
    }

    /** Se detiene al llegar al final (el corte o el final del audio). */
    private scheduleEnd(): void {
        window.clearTimeout(this.endTimer);
        const t = this.timeOf(this.end);
        if (t === null) return;
        this.endTimer = window.setTimeout(() => this.handleEnd(), (t - this.ctx.currentTime + 0.1) * 1000);
    }

    /**
     * Fundido de salida del corte: volumen completo hasta `at − fade` y de ahí
     * a 0 en `at` (retomado a mitad si se empieza dentro). Sin corte, 1.
     */
    private scheduleTail(): void {
        const g = this.tail.gain;
        const n = this.ctx.currentTime;
        try {
            g.cancelScheduledValues(0);
            g.setValueAtTime(1, n);
            if (!this.playing || !this.cut) return;
            const end = this.end;
            const fade = Math.min(this.cut.fade, end);
            const t0 = Math.max(n + 0.01, this.startAt);
            const p0 = this.offset + (t0 - this.startAt);
            if (p0 >= end) return;
            if (fade <= 0.01) {
                g.setValueAtTime(0, this.startAt + (end - this.offset)); // corte seco
                return;
            }
            const fadeStart = end - fade;
            if (p0 < fadeStart) {
                g.setValueCurveAtTime(fadeOutCurve(0), this.startAt + (fadeStart - this.offset), fade);
            } else {
                const x = (p0 - fadeStart) / fade;
                g.setValueAtTime(Math.cos((x * Math.PI) / 2), n);
                g.setValueCurveAtTime(fadeOutCurve(x), t0, Math.max(0.02, end - p0));
            }
        } catch {
            g.value = 1;
        }
    }

    pause(): void {
        this.offset = this.now();
        this.stopSources();
        this.playing = false;
        this.bus.refresh();
        window.clearTimeout(this.endTimer);
        this.scheduleGains();
        this.scheduleTail();
    }

    /** Momento (reloj del AudioContext) en que sonará la posición `pos`; null si está en pausa. */
    timeOf(pos: number): number | null {
        return this.playing ? this.startAt + (pos - this.offset) : null;
    }

    /**
     * Fundido de toda la canción (crossfade), de igual potencia: 'in' sube de 0 a 1
     * y 'out' baja de 1 a 0, empezando en `at` y durante `seconds` (0 = corte seco).
     */
    fade(kind: 'in' | 'out', at: number, seconds: number): void {
        const g = this.out.gain;
        const n = this.ctx.currentTime;
        // La curva no puede empezar justo donde va el valor inicial (el navegador lo rechaza).
        at = Math.max(at, n + 0.01);
        this.resetGain(kind === 'in' ? 0 : 1);
        if (seconds <= 0.01) g.setValueAtTime(kind === 'in' ? 1 : 0, at);
        else g.setValueCurveAtTime(equalPowerCurve(kind), at, seconds);
    }

    /** Quita cualquier fundido: volumen completo ya. */
    clearFade(): void {
        this.resetGain(1);
    }

    /** Cancela lo programado en el fundido (también una curva a medias) y fija `v` ya. */
    private resetGain(v: number): void {
        const g = this.out.gain;
        const n = this.ctx.currentTime;
        try {
            g.cancelScheduledValues(0);
            g.setValueAtTime(v, n);
        } catch {
            g.value = v;
        }
    }

    /**
     * Dónde empieza y termina de verdad la música con la mezcla actual: la primera
     * y la última muestra por encima de −45 dBFS en alguna pista que suene. Los
     * silencios del principio y del final no se esperan al encadenar canciones.
     */
    musicBounds(thresholdDb = MUSIC_THRESHOLD_DB): { start: number; end: number } {
        const anySolo = this.state.some((t) => t.solo);
        const threshold = 10 ** (thresholdDb / 20);
        let start = Infinity;
        let end = 0;
        for (const st of this.state) {
            const tr = this.tracks.get(st.id);
            if (!tr || !isAudible(st, anySolo) || st.volume <= 0) continue;
            const chs: Float32Array[] = [];
            for (let c = 0; c < tr.buffer.numberOfChannels; c++) chs.push(tr.buffer.getChannelData(c));
            const b = soundBounds(chs, tr.buffer.sampleRate, threshold / st.volume);
            if (!b) continue;
            start = Math.min(start, b.start);
            end = Math.max(end, b.end);
        }
        if (!Number.isFinite(start) || end <= start) return { start: 0, end: this.end };
        return { start: Math.min(start, MAX_LEAD_TRIM, this.end), end: Math.min(end, this.end) };
    }

    seek(t: number): void {
        t = Math.min(this.end, Math.max(0, t));
        if (this.playing) {
            this.stopSources();
            this.playing = false;
            this.offset = t;
            void this.play();
        } else {
            this.offset = t;
            this.scheduleGains();
        }
    }

    /** Audio decodificado de una pista (para exportar la mezcla). */
    buffer(id: number): AudioBuffer | undefined {
        return this.tracks.get(id)?.buffer;
    }

    /** Suelta la canción. El AudioContext es compartido: no se cierra. */
    destroy(): void {
        window.clearTimeout(this.endTimer);
        this.stopSources();
        this.playing = false;
        this.onEnded = null;
        this.out.disconnect();
        this.pitchStage.destroy();
        this.tail.disconnect();
        for (const t of this.tracks.values()) t.gain.disconnect();
        this.tracks.clear();
        this.bus.remove(this);
    }

    private handleEnd(): void {
        if (!this.playing) return;
        if (this.now() >= this.end - 0.05) {
            this.pause();
            this.offset = this.end;
            this.onEnded?.();
        }
    }

    private stopSources(): void {
        for (const t of this.tracks.values()) {
            if (t.src) {
                try {
                    t.src.stop();
                } catch {
                    /* ya detenida */
                }
                t.src.disconnect();
                t.src = null;
            }
        }
    }

    /** Programa la ganancia de cada pista: volumen base y silencios por venir. */
    private scheduleGains(): void {
        const n = this.ctx.currentTime;
        const anySolo = this.state.some((t) => t.solo);
        const t0 = this.playing ? Math.max(n, this.startAt) : n;
        const p0 = this.playing ? this.offset + (t0 - this.startAt) : this.offset;

        for (const st of this.state) {
            const tr = this.tracks.get(st.id);
            if (!tr) continue;
            const g = tr.gain.gain;
            g.cancelScheduledValues(n);
            g.setValueAtTime(g.value, n);
            const base = isAudible(st, anySolo) ? st.volume : 0;
            const regs = effectiveSilences(this.silences, st.id, this.duration, st.zonesOff);
            const inside = regs.some((r) => p0 >= r.start && p0 < r.end);
            g.setTargetAtTime(inside ? 0 : base, n, 0.012);
            if (this.playing && base > 0) {
                for (const r of regs) {
                    if (r.end <= p0) continue;
                    if (r.start > p0) g.setTargetAtTime(0, t0 + (r.start - p0), SILENCE_TAU);
                    g.setTargetAtTime(base, t0 + (r.end - p0), SILENCE_TAU);
                }
            }
        }
    }
}

/**
 * Descarga una pista con progreso y la decodifica.
 * onProgress recibe bytes descargados y total (si el servidor lo indica).
 */
export async function loadTrack(
    ctx: AudioContext,
    url: string,
    onProgress: (loaded: number, total: number | null) => void,
    signal: AbortSignal,
): Promise<AudioBuffer> {
    const res = await fetch(url, { credentials: 'same-origin', signal });
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    const total = Number(res.headers.get('Content-Length')) || null;

    let data: ArrayBuffer;
    if (res.body) {
        const reader = res.body.getReader();
        const chunks: Uint8Array[] = [];
        let loaded = 0;
        for (;;) {
            const { done, value } = await reader.read();
            if (done) break;
            chunks.push(value);
            loaded += value.length;
            onProgress(loaded, total);
        }
        const all = new Uint8Array(loaded);
        let pos = 0;
        for (const c of chunks) {
            all.set(c, pos);
            pos += c.length;
        }
        data = all.buffer;
    } else {
        data = await res.arrayBuffer();
        onProgress(data.byteLength, data.byteLength);
    }
    return ctx.decodeAudioData(data);
}
