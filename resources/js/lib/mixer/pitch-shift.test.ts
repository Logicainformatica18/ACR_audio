import { describe, expect, it } from 'vitest';
import { centsToFix440, clampCents, clampSemitones, estimateLag, pitchRatio, shiftChannels } from './pitch-shift';
import { RealtimeShifter, SHIFTER_LATENCY } from './realtime-shifter';

const SR = 44100;

function tone(freq: number, seconds: number, amp = 0.5): Float32Array {
    const x = new Float32Array(Math.round(seconds * SR));
    for (let i = 0; i < x.length; i++) x[i] = amp * Math.sin((2 * Math.PI * freq * i) / SR);
    return x;
}

/** Frecuencia dominante por cruces por cero (tono puro). */
function frequency(x: Float32Array): number {
    const a = Math.floor(x.length * 0.25);
    const b = Math.floor(x.length * 0.75);
    let first = -1;
    let last = -1;
    let crossings = 0;
    for (let i = a + 1; i < b; i++) {
        if (x[i - 1] < 0 && x[i] >= 0) {
            const t = i - 1 + -x[i - 1] / (x[i] - x[i - 1]);
            if (first < 0) first = t;
            else crossings++;
            last = t;
        }
    }
    return (crossings * SR) / (last - first);
}

/** Centro de energía (en segundos) de cada ráfaga, buscando en [inicio − 0,1 s, inicio + 0,9 s]. */
function centers(x: Float32Array, starts: number[]): number[] {
    return starts.map((t) => {
        let m = 0;
        let w = 0;
        for (let i = Math.round((t - 0.1) * SR); i < Math.min(x.length, Math.round((t + 0.9) * SR)); i++) {
            m += i * x[i] * x[i];
            w += x[i] * x[i];
        }
        return m / w / SR;
    });
}

const STARTS = [0.5, 2, 3.5];

/** Ráfagas de La de 0,5 s cada 1,5 s. */
function bursts(): Float32Array {
    const x = new Float32Array(SR * 6);
    for (const start of STARTS) x.set(tone(440, 0.5), Math.round(start * SR));
    return x;
}

describe('relación de tono y controles', () => {
    it('semitonos y cents', () => {
        expect(pitchRatio(0, 0)).toBe(1);
        expect(pitchRatio(12, 0)).toBeCloseTo(2, 10);
        expect(pitchRatio(-12, 0)).toBeCloseTo(0.5, 10);
        expect(pitchRatio(2, 0)).toBeCloseTo(1.122462, 5);
        expect(pitchRatio(0, 50)).toBeCloseTo(pitchRatio(1, -50), 10);
    });

    it('límites: −12 a +12 semitonos y −50 a +50 cents', () => {
        expect(clampSemitones(15)).toBe(12);
        expect(clampSemitones(-13)).toBe(-12);
        expect(clampCents(73)).toBe(50);
        expect(clampCents(-12.4)).toBe(-12);
    });

    it('«Corregir a 440» baja lo que la canción está alta', () => {
        expect(centsToFix440(12.3)).toBe(-12);
        expect(centsToFix440(-23.5)).toBe(24);
        expect(centsToFix440(0)).toBe(0);
    });
});

describe('exportar con el tono (núcleo de SoundTouch)', () => {
    it('un La (440 Hz) +3 semitonos da Do (≈523,25 Hz) con la misma duración', async () => {
        const la = tone(440, 3);
        const [l, r] = await shiftChannels([la, la], SR, pitchRatio(3, 0));
        expect(l.length).toBe(la.length);
        expect(r.length).toBe(la.length);
        expect(frequency(l)).toBeCloseTo(523.25, 0);
    });

    it('el ajuste fino en cents también se aplica', async () => {
        const [l] = await shiftChannels([tone(446, 3)], SR, pitchRatio(0, centsToFix440(1200 * Math.log2(446 / 440))));
        expect(Math.abs(frequency(l) - 440)).toBeLessThan(0.6);
    });

    it.each([-12, -5, 3, 7, 12])('a %i semitonos queda alineada con el original y la velocidad no cambia', async (semis) => {
        const x = bursts();
        const [y] = await shiftChannels([x], SR, pitchRatio(semis, 0));
        const a = centers(x, STARTS);
        const b = centers(y, STARTS);
        // Cada nota sigue en su lugar (SoundTouch trabaja en fragmentos de 40–80 ms: ±50 ms)
        // y la separación entre notas no cambia (la velocidad es la misma).
        for (let i = 0; i < a.length; i++) expect(Math.abs(b[i] - a[i])).toBeLessThan(0.05);
        expect(Math.abs(b[2] - b[0] - (a[2] - a[0]))).toBeLessThan(0.03);
    });

    it('sin cambio devuelve el audio tal cual', async () => {
        const x = tone(440, 1);
        const out = await shiftChannels([x, x], SR, 1);
        expect(out[0]).toBe(x);
    });

    it('estimateLag encuentra un retraso conocido', () => {
        const x = bursts();
        const lag = 5000;
        const y = new Float32Array(x.length);
        y.set(x.subarray(0, x.length - lag), lag);
        expect(Math.abs(estimateLag(x, y, SR) - lag)).toBeLessThanOrEqual(128);
    });
});

describe('en tiempo real (bloques de 128 muestras, como el AudioWorklet)', () => {
    /** Reproduce 12 s de un tono continuo; `ratioAt(bloque)` mueve el control mientras suena. */
    function play(ratioAt: (block: number) => number, input = tone(220, 12)) {
        const rt = new RealtimeShifter(SR);
        const out = new Float32Array(input.length);
        const right = new Float32Array(128);
        let maxBuffered = 0;
        for (let b = 0, k = 0; b + 128 <= input.length; b += 128, k++) {
            rt.setPitch(ratioAt(k));
            const block = input.subarray(b, b + 128);
            rt.process(block, block, out.subarray(b, b + 128), right);
            if (b > SR) maxBuffered = Math.max(maxBuffered, rt.buffered);
        }
        return { out, underruns: rt.underruns, maxBuffered };
    }

    /** Mayor salto entre dos muestras seguidas, una vez que empezó a sonar. */
    function maxJump(x: Float32Array): number {
        let m = 0;
        const end = Math.floor(x.length / 128) * 128; // el último bloque incompleto no se procesa
        for (let i = SR; i < end; i++) m = Math.max(m, Math.abs(x[i] - x[i - 1]));
        return m;
    }

    // Un seno de amplitud 0,5 a f Hz cambia como mucho 0,5·2π·f/SR por muestra: a 440 Hz (+12) ≈ 0,031.
    const SMOOTH = (0.5 * 2 * Math.PI * 440) / SR;
    const BLOCKS = Math.floor((12 * SR) / 128);
    /** Deslizamiento de 30 ms, como el AudioParam del reproductor. */
    const glide = (target: (k: number) => number) => {
        let r = target(0);
        return (k: number) => (r += (target(k) - r) * (1 - Math.exp(-128 / SR / 0.03)));
    };

    it.each([-12, -5, 0, 2, 7, 12])('tono fijo (%i semitonos): sin cortes ni saltos', (semis) => {
        const { out, underruns } = play(() => pitchRatio(semis, 0));
        expect(underruns).toBe(0);
        expect(maxJump(out)).toBeLessThan(SMOOTH * 1.2);
        expect(frequency(out.subarray(SR * 2))).toBeCloseTo(220 * pitchRatio(semis, 0), 0);
    });

    it('arrastrar el deslizador de −12 a +12 mientras suena: sin cortes ni saltos', () => {
        const { out, underruns } = play(glide((k) => pitchRatio(-12 + (24 * k) / BLOCKS, 0)));
        expect(underruns).toBe(0);
        expect(maxJump(out)).toBeLessThan(SMOOTH * 1.2);
    });

    it('cruzar el tono original (0 a +4 y de vuelta) y los botones − / +: sin cortes', () => {
        const vals = [0, 3, -2, 7, -12, 0, 1, -1, 4, 0];
        const steps = play(glide((k) => pitchRatio(vals[Math.floor(k / 300) % vals.length], 0)));
        expect(steps.underruns).toBe(0);
        expect(maxJump(steps.out)).toBeLessThan(SMOOTH * 1.2);
        const cents = play(glide((k) => pitchRatio(0, -50 + ((k * 2) % 101))));
        expect(cents.underruns).toBe(0);
        expect(maxJump(cents.out)).toBeLessThan(SMOOTH * 1.2);
    });

    it.each([-12, -5, 3, 12])('a %i semitonos la velocidad no cambia: el retardo se mantiene (~0,27 s) durante 60 s', (semis) => {
        const starts = [5, 20, 35, 50];
        const x = new Float32Array(SR * 60);
        for (const t of starts) x.set(tone(220, 0.5), Math.round(t * SR));
        const { out, underruns, maxBuffered } = play(() => pitchRatio(semis, 0), x);
        const at = (z: Float32Array, t: number) => centers(z, [t])[0];
        const delays = starts.map((t) => at(out, t + 0.2) - at(x, t));
        expect(underruns).toBe(0);
        // El colchón oscila ±70 ms (SoundTouch entrega el audio por fragmentos), pero no crece ni se agota.
        for (const d of delays) expect(Math.abs(d - SHIFTER_LATENCY)).toBeLessThan(0.11);
        expect(Math.abs(delays[3] - delays[0])).toBeLessThan(0.1);
        expect(maxBuffered).toBeLessThan(SR * 0.3);
    });
});
