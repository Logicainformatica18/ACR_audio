/**
 * Cambio de tono en tiempo real, sin cambiar la velocidad, con SoundTouch
 * (@soundtouchjs/core, licencia MPL-2.0).
 *
 * - En el reproductor, `PitchStage` va al final de la canción (después de
 *   mezclar todas las pistas, antes del volumen general): la canción completa
 *   cambia de tono. Con el tono original y el panel cerrado el audio va
 *   directo, sin pasar por SoundTouch.
 * - Al exportar, `shiftChannels` aplica el mismo algoritmo a la mezcla ya
 *   renderizada y la vuelve a alinear.
 */
import processorUrl from './pitch-processor.ts?worker&url';
import { SHIFTER_LATENCY } from './realtime-shifter';

export const MAX_SEMITONES = 12;
export const MAX_CENTS = 50;
/** Más allá de esto la calidad baja notablemente, sobre todo en la voz. */
export const WARN_SEMITONES = 4;
/** Retardo del audio con el cambio de tono activo (se compensa en el video). */
export const PITCH_LATENCY = SHIFTER_LATENCY;
/** Constante de tiempo al mover el control: el tono se desliza, sin saltos ni clics. */
const GLIDE = 0.03;
/** Fundido entre el audio directo y el de SoundTouch al activarlo mientras suena. */
const SWITCH_FADE = 0.08;
/** Nombre registrado en pitch-processor.ts. */
const PROCESSOR = 'acr-pitch';

/** Relación de frecuencias para semitonos + cents (2 semitonos -> 1,1225). */
export function pitchRatio(semitones: number, cents: number): number {
    return Math.pow(2, (semitones + cents / 100) / 12);
}

const toInt = (n: number) => Math.round(n) + 0; // + 0: sin «−0»
export const clampSemitones = (n: number) => toInt(Math.max(-MAX_SEMITONES, Math.min(MAX_SEMITONES, n)));
export const clampCents = (n: number) => toInt(Math.max(-MAX_CENTS, Math.min(MAX_CENTS, n)));

/** Cents que corrigen una afinación detectada a 440 (443 Hz, +12 cents -> −12). */
export const centsToFix440 = (detectedCents: number) => clampCents(-detectedCents);

const registered = new WeakMap<BaseAudioContext, Promise<void>>();

/** Carga el procesador de tono en el contexto (una vez). Falla sin https ni localhost. */
export function registerPitchProcessor(ctx: BaseAudioContext): Promise<void> {
    if (!ctx.audioWorklet) {
        return Promise.reject(new Error('El navegador no permite el cambio de tono aquí: abre la app con https o desde localhost.'));
    }
    let p = registered.get(ctx);
    if (!p) {
        p = ctx.audioWorklet.addModule(processorUrl);
        p.catch(() => registered.delete(ctx));
        registered.set(ctx, p);
    }
    return p;
}

type PitchNode = AudioWorkletNode & { pitch: AudioParam };

/**
 * Etapa de tono de una canción: entrada -> (directo | SoundTouch) -> salida.
 *
 * El camino por SoundTouch se activa al abrir el panel de tono (o con un tono
 * distinto del original) y se queda mientras el panel está abierto: así mover
 * los controles nunca cambia de camino ni corta, solo desliza el tono. Con el
 * tono original y el panel cerrado vuelve al camino directo (al pausar o al
 * volver a reproducir).
 */
export class PitchStage {
    private readonly dry: GainNode;
    private readonly wet: GainNode;
    private node: PitchNode | null = null;
    private ratio = 1;
    private armed = false;
    private wetOn = false;
    private pending: Promise<void> | null = null;
    private destroyed = false;
    /** Último error (por ejemplo, sin AudioWorklet). */
    error: string | null = null;

    constructor(
        private readonly ctx: AudioContext,
        private readonly input: AudioNode,
        private readonly output: AudioNode,
    ) {
        this.dry = ctx.createGain();
        this.wet = ctx.createGain();
        this.wet.gain.value = 0;
        input.connect(this.dry).connect(output);
        this.wet.connect(output);
    }

    /** Retardo actual del audio que se oye (0 si va directo). */
    get latency(): number {
        return this.wetOn ? PITCH_LATENCY : 0;
    }

    /**
     * Cambia el tono al instante (se desliza en ~30 ms). `armed`: el panel
     * está abierto y se mantiene el camino por SoundTouch aunque el tono sea
     * el original.
     */
    async set(semitones: number, cents: number, armed: boolean, playing: boolean): Promise<void> {
        this.ratio = pitchRatio(semitones, cents);
        this.armed = armed;
        if (this.node) this.node.pitch.setTargetAtTime(this.ratio, this.ctx.currentTime, GLIDE);
        if (this.wanted) {
            if (!this.wetOn) await this.useWet(playing);
        } else if (!playing) {
            this.useDry(); // en pausa no se oye: directo ya; sonando, al pausar o saltar
        }
    }

    /**
     * Antes de empezar a sonar (play o salto): un SoundTouch nuevo y vacío,
     * para que no suene un instante del punto anterior; o el camino directo.
     */
    restart(): void {
        if (!this.wanted) {
            this.useDry();
            return;
        }
        if (!this.wetOn || !this.node) return;
        const fresh = this.createNode();
        if (!fresh) return;
        this.drop(this.node);
        this.node = fresh;
    }

    destroy(): void {
        this.destroyed = true;
        if (this.node) this.drop(this.node);
        this.dry.disconnect();
        this.wet.disconnect();
    }

    private get wanted(): boolean {
        return this.armed || this.ratio !== 1;
    }

    private createNode(): PitchNode | null {
        try {
            const node = new AudioWorkletNode(this.ctx, PROCESSOR, {
                numberOfInputs: 1,
                numberOfOutputs: 1,
                outputChannelCount: [2],
                channelCount: 2,
                channelCountMode: 'explicit',
            }) as PitchNode;
            node.pitch = node.parameters.get('pitch')!;
            node.pitch.value = this.ratio;
            this.input.connect(node);
            node.connect(this.wet);
            this.error = null;
            return node;
        } catch (e) {
            this.error = e instanceof Error ? e.message : String(e);
            return null;
        }
    }

    private drop(node: PitchNode): void {
        try {
            this.input.disconnect(node);
        } catch {
            // ya estaba desconectado
        }
        node.disconnect();
    }

    private async useWet(playing: boolean): Promise<void> {
        if (!this.pending) {
            this.pending = registerPitchProcessor(this.ctx)
                .catch((e) => {
                    this.error = e instanceof Error ? e.message : String(e);
                })
                .finally(() => (this.pending = null));
        }
        await this.pending;
        if (this.destroyed || this.wetOn || !this.wanted) return;
        if (!this.node) this.node = this.createNode();
        if (!this.node) return;
        this.node.pitch.value = this.ratio;
        this.wetOn = true;
        this.crossfade(1, playing ? SWITCH_FADE : 0);
    }

    private useDry(): void {
        if (!this.wetOn) return;
        this.wetOn = false;
        this.crossfade(0, 0);
        if (this.node) {
            this.drop(this.node);
            this.node = null;
        }
    }

    /** Equal power entre directo y SoundTouch (to = 1: todo por SoundTouch). */
    private crossfade(to: 0 | 1, seconds: number): void {
        const now = this.ctx.currentTime;
        for (const [g, target] of [
            [this.wet.gain, to],
            [this.dry.gain, 1 - to],
        ] as const) {
            g.cancelScheduledValues(0);
            if (seconds <= 0) g.setValueAtTime(target, now);
            else {
                const from = g.value;
                const curve = new Float32Array(32).map((_, i) => {
                    const x = i / 31;
                    return target > from ? Math.sin((x * Math.PI) / 2) : Math.cos((x * Math.PI) / 2);
                });
                g.setValueCurveAtTime(curve, now + 0.005, seconds);
            }
        }
    }
}

// ---------------------------------------------------------------- exportar

/**
 * Retardo (en muestras) de `shifted` respecto de `original`: compara el
 * centro de energía de cada sonido aislado (ráfagas separadas por silencio).
 * El tono cambia la onda, pero no dónde está cada sonido.
 */
export function estimateLag(original: Float32Array, shifted: Float32Array, sr: number, maxLagSeconds = 0.4): number {
    const hop = 64;
    const env = (x: Float32Array) => {
        const out = new Float32Array(Math.floor(x.length / hop));
        for (let f = 0; f < out.length; f++) {
            let s = 0;
            for (let i = f * hop; i < (f + 1) * hop; i++) s += x[i] * x[i];
            out[f] = s;
        }
        return out;
    };
    const a = env(original);
    const b = env(shifted);
    const peak = a.reduce((m, v) => Math.max(m, v), 0);
    const maxLag = Math.round((maxLagSeconds * sr) / hop);
    // Ráfagas del original: tramos con energía.
    const lags: number[] = [];
    for (let f = 0; f < a.length; ) {
        if (a[f] < peak * 1e-3) {
            f++;
            continue;
        }
        let g = f;
        while (g < a.length && a[g] >= peak * 1e-3) g++;
        const centroid = (e: Float32Array, from: number, to: number) => {
            let m = 0;
            let w = 0;
            for (let i = Math.max(0, from); i < Math.min(e.length, to); i++) {
                m += i * e[i];
                w += e[i];
            }
            return w > 0 ? m / w : NaN;
        };
        const ca = centroid(a, f, g);
        const cb = centroid(b, f - Math.round((0.1 * sr) / hop), g + maxLag); // SoundTouch puede adelantar un poco el inicio
        if (Number.isFinite(cb)) lags.push((cb - ca) * hop);
        f = g;
    }
    lags.sort((x, y) => x - y);
    return lags.length ? Math.max(0, Math.round(lags[Math.floor(lags.length / 2)])) : 0;
}

/**
 * Retardo de SoundTouch para un tono, medido con notas sintéticas de
 * distintas duraciones y alturas (en muestras). SoundTouch trabaja en
 * fragmentos de 40–80 ms, así que cada nota puede quedar ±20–40 ms corrida:
 * se usa la mediana.
 */
async function calibrateLag(sr: number, ratio: number): Promise<number> {
    const { SoundTouch } = await import('@soundtouchjs/core');
    const st = new SoundTouch({ sampleRate: sr });
    st.pitch = ratio;
    const lengths = [0.12, 0.5, 0.2, 0.8, 0.3, 0.15, 0.6, 0.25, 1, 0.4, 0.18];
    const GAP = 0.5; // la búsqueda (0,4 s) no alcanza la nota siguiente
    const total = Math.round(sr * (lengths.reduce((t, l) => t + l + GAP, 0) + 0.3));
    const x = new Float32Array(total);
    let at = Math.round(sr * 0.3);
    lengths.forEach((len, k) => {
        const f0 = 110 * Math.pow(2, (k * 5) / 12);
        const n = Math.round(sr * len);
        for (let i = 0; i < n; i++) {
            const w = Math.min(1, i / 64, (n - i) / 64); // ataque y final rápidos, como una nota
            const ph = (2 * Math.PI * f0 * i) / sr;
            x[at + i] = w * 0.4 * (Math.sin(ph) + 0.5 * Math.sin(2 * ph) + 0.25 * Math.sin(3 * ph));
        }
        at += n + Math.round(sr * GAP);
    });
    const y = runSoundTouch(st, x, x, sr)[0];
    return estimateLag(x, y, sr);
}

type St = InstanceType<typeof import('@soundtouchjs/core').SoundTouch>;

/** Pasa todo por SoundTouch (más silencio al final para vaciarlo). Sin alinear. */
function runSoundTouch(st: St, left: Float32Array, right: Float32Array, sr: number): [Float32Array, Float32Array] {
    const n = left.length;
    const total = n + Math.ceil(sr * 0.6);
    const outL = new Float32Array(total + sr);
    const outR = new Float32Array(total + sr);
    const BLOCK = 8192;
    const inBuf = new Float32Array(BLOCK * 2);
    const scratch = { buf: new Float32Array(BLOCK * 4) };
    let written = 0;
    for (let b = 0; b < total; b += BLOCK) {
        const len = Math.min(BLOCK, total - b);
        for (let i = 0; i < len; i++) {
            const idx = b + i;
            inBuf[2 * i] = idx < n ? left[idx] : 0;
            inBuf[2 * i + 1] = idx < n ? right[idx] : 0;
        }
        st.inputBuffer.putSamples(inBuf, 0, len);
        st.process();
        written = drain(st, outL, outR, written, scratch);
    }
    return [outL, outR];
}

function drain(st: St, outL: Float32Array, outR: Float32Array, written: number, scratch: { buf: Float32Array }): number {
    let avail = st.outputBuffer.frameCount;
    while (avail > 0) {
        const take = Math.min(avail, 16384);
        if (scratch.buf.length < take * 2) scratch.buf = new Float32Array(take * 2);
        const buf = scratch.buf;
        st.outputBuffer.extract(buf, 0, take);
        st.outputBuffer.receive(take);
        for (let i = 0; i < take && written < outL.length; i++, written++) {
            outL[written] = buf[2 * i];
            outR[written] = buf[2 * i + 1];
        }
        avail -= take;
    }
    return written;
}

/**
 * Cambia el tono de una mezcla ya renderizada (para exportar), con el mismo
 * algoritmo que el reproductor. Devuelve canales con la misma longitud y
 * alineados con el original (se descuenta el retardo de SoundTouch).
 */
export async function shiftChannels(
    channels: Float32Array[],
    sr: number,
    ratio: number,
    onProgress: (fraction: number) => void = () => {},
    signal?: AbortSignal,
): Promise<Float32Array[]> {
    if (ratio === 1) return channels;
    const { SoundTouch } = await import('@soundtouchjs/core');
    const lag = await calibrateLag(sr, ratio);
    const st = new SoundTouch({ sampleRate: sr });
    st.pitch = ratio;
    const left = channels[0];
    const right = channels[1] ?? channels[0];
    const n = left.length;
    const total = n + Math.ceil(sr * 0.6); // silencio al final para vaciar SoundTouch
    const outL = new Float32Array(total + sr);
    const outR = new Float32Array(total + sr);
    const BLOCK = 8192;
    const inBuf = new Float32Array(BLOCK * 2);
    const scratch = { buf: new Float32Array(BLOCK * 4) };
    let written = 0;

    for (let b = 0, k = 0; b < total; b += BLOCK, k++) {
        const len = Math.min(BLOCK, total - b);
        for (let i = 0; i < len; i++) {
            const idx = b + i;
            inBuf[2 * i] = idx < n ? left[idx] : 0;
            inBuf[2 * i + 1] = idx < n ? right[idx] : 0;
        }
        st.inputBuffer.putSamples(inBuf, 0, len);
        st.process();
        written = drain(st, outL, outR, written, scratch);
        if (k % 16 === 15) {
            onProgress(b / total);
            await new Promise((r) => setTimeout(r, 0)); // no congelar la página
            if (signal?.aborted) throw new DOMException('Cancelado', 'AbortError');
        }
    }
    onProgress(1);

    const align = (x: Float32Array) => {
        const y = new Float32Array(n);
        y.set(x.subarray(lag, Math.min(x.length, lag + n)));
        return y;
    };
    return channels.length > 1 ? [align(outL), align(outR)] : [align(outL)];
}
