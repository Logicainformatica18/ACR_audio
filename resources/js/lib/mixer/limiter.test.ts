import {
    compressorMakeup,
    limitTruePeak,
    MAX_VOLUME,
    needsLimiter,
    setLimiter,
    sliderToVolume,
    truePeakDb,
    volumeLabel,
    volumeToSlider,
} from '@/lib/mixer/limiter';
import { describe, expect, it } from 'vitest';

const FS = 48000;

/** Seno estéreo a fs/frac (casos 15-19 de EBU Tech 3341), con fundido de 10 ms. */
function tpSine(frac: number, amp: number, phaseDeg: number, seconds = 0.5): Float32Array[] {
    const n = Math.round(seconds * FS);
    const fade = Math.round(0.01 * FS);
    const x = new Float32Array(n);
    for (let i = 0; i < n; i++) {
        const ramp = Math.min(1, i / fade, (n - 1 - i) / fade);
        x[i] = ramp * amp * Math.sin((2 * Math.PI * i) / frac + (phaseDeg * Math.PI) / 180);
    }
    return [x, x.slice()];
}

function sine(freq: number, amp: number, seconds: number, sr = FS): Float32Array[] {
    const x = new Float32Array(Math.round(seconds * sr));
    for (let i = 0; i < x.length; i++) x[i] = amp * Math.sin((2 * Math.PI * freq * i) / sr);
    return [x, x.slice()];
}

/** Amplitud de una frecuencia (Goertzel) en un tramo. */
function amplitudeAt(x: Float32Array, freq: number, sr: number): number {
    const w = (2 * Math.PI * freq) / sr;
    let s1 = 0;
    let s2 = 0;
    for (let i = 0; i < x.length; i++) {
        const s = x[i] + 2 * Math.cos(w) * s1 - s2;
        s2 = s1;
        s1 = s;
    }
    return Math.sqrt(s1 * s1 + s2 * s2 - 2 * Math.cos(w) * s1 * s2) / (x.length / 2);
}

/** Ruido con golpes, normalizado a pico 0,7: parecido a una pista real. */
function music(seconds = 3, sr = 44100, seed = 1): Float32Array[] {
    let s = seed;
    const rnd = () => ((s = (s * 1103515245 + 12345) % 2147483648) / 2147483648) * 2 - 1;
    const n = Math.round(seconds * sr);
    const l = new Float32Array(n);
    const r = new Float32Array(n);
    let env = 0;
    for (let i = 0; i < n; i++) {
        if (i % Math.round(sr / 2) === 0) env = 1;
        env *= 0.9995;
        const hit = env * Math.sin((2 * Math.PI * 60 * i) / sr);
        l[i] = 0.15 * rnd() + 0.5 * hit;
        r[i] = 0.15 * rnd() + 0.4 * hit;
    }
    let peak = 0;
    for (let i = 0; i < n; i++) peak = Math.max(peak, Math.abs(l[i]), Math.abs(r[i]));
    for (let i = 0; i < n; i++) {
        l[i] *= 0.7 / peak;
        r[i] *= 0.7 / peak;
    }
    return [l, r];
}

const scale = (chs: Float32Array[], g: number) => chs.map((c) => c.map((v) => v * g));

describe('deslizador de volumen', () => {
    it('0-1 sigue siendo 0-100 % y 1-2 es 0 a +12 dB', () => {
        expect(sliderToVolume(0.5)).toBe(0.5);
        expect(sliderToVolume(1)).toBe(1);
        expect(20 * Math.log10(sliderToVolume(1.5))).toBeCloseTo(6, 6);
        expect(sliderToVolume(2)).toBeCloseTo(MAX_VOLUME, 6);
        for (const v of [0, 0.3, 1, 1.7, 2.5, MAX_VOLUME]) expect(sliderToVolume(volumeToSlider(v))).toBeCloseTo(v, 6);
    });

    it('muestra % hasta 100 y dB por encima', () => {
        expect(volumeLabel(0.75)).toBe('75%');
        expect(volumeLabel(1)).toBe('100%');
        expect(volumeLabel(10 ** (6 / 20))).toBe('+6,0 dB');
    });

    it('el limitador solo actúa si alguna pista pasa de 0 dB', () => {
        expect(needsLimiter([1, 0.5, 1])).toBe(false);
        expect(needsLimiter([1, 1.5])).toBe(true);
    });
});

describe('compresor del navegador como limitador', () => {
    it('compensa su ganancia automática (especificación de Web Audio)', () => {
        expect(compressorMakeup(0, 1)).toBe(1);
        expect(20 * Math.log10(compressorMakeup(-1, 20))).toBeCloseTo(0.57, 2);
    });

    it('apagado queda transparente; encendido limita (umbral -2 dB, ratio 20)', () => {
        const p = () => ({ value: NaN });
        const nodes = { compressor: { threshold: p(), knee: p(), ratio: p(), attack: p(), release: p() }, makeupCompensation: { gain: p() } };
        setLimiter(nodes as never, false);
        expect(nodes.compressor.ratio.value).toBe(1);
        expect(nodes.makeupCompensation.gain.value).toBe(1);
        setLimiter(nodes as never, true);
        expect(nodes.compressor.threshold.value).toBe(-2);
        expect(nodes.compressor.ratio.value).toBe(20);
        expect(nodes.compressor.attack.value).toBe(0);
        expect(nodes.makeupCompensation.gain.value).toBeCloseTo(1 / compressorMakeup(-2, 20), 10);
    });
});

describe('pico real (EBU Tech 3341, casos 15-19; tolerancia +0,2 / -0,4 dB)', () => {
    const cases: [string, Float32Array[], number][] = [
        ['15: fs/4, 0°', tpSine(4, 0.5, 0), -6],
        ['16: fs/4, 45°', tpSine(4, 0.5, 45), -6],
        ['17: fs/6, 60°', tpSine(6, 0.5, 60), -6],
        ['18: fs/8, 67,5°', tpSine(8, 0.5, 67.5), -6],
        ['19: fs/4, 45°, 1,41', tpSine(4, 1.41, 45), 3],
    ];
    for (const [name, x, expected] of cases)
        it(`caso ${name}`, () => {
            const tp = truePeakDb(x);
            expect(tp).toBeLessThanOrEqual(expected + 0.2);
            expect(tp).toBeGreaterThanOrEqual(expected - 0.4);
        });
});

describe('limitador de pico real', () => {
    it('+12 dB sobre una pista no pasa de -1 dBTP (medido con x16)', () => {
        const x = scale(music(), MAX_VOLUME);
        const reduction = limitTruePeak(x, 44100);
        expect(truePeakDb(x, 16)).toBeLessThanOrEqual(-1 + 0.01);
        expect(reduction).toBeGreaterThan(6);
    });

    it('no recorta la onda: un seno subido 12 dB sigue siendo un seno', () => {
        const x = scale(sine(1000, 10 ** (-3 / 20), 1.5), MAX_VOLUME);
        limitTruePeak(x, FS);
        const part = x[0].subarray(FS / 2, FS / 2 + FS / 2); // tramo estable
        const fundamental = amplitudeAt(part, 1000, FS);
        for (const h of [2, 3, 5, 7]) expect(20 * Math.log10(amplitudeAt(part, 1000 * h, FS) / fundamental)).toBeLessThan(-60);
        expect(20 * Math.log10(fundamental)).toBeCloseTo(-1, 1);
    });

    it('los dos canales reciben la misma ganancia', () => {
        const x = scale(music(), 4);
        const before = x.map((c) => c.slice());
        limitTruePeak(x, 44100);
        for (let i = 0; i < x[0].length; i += 97) {
            if (Math.abs(before[0][i]) < 1e-3 || Math.abs(before[1][i]) < 1e-3) continue;
            expect(x[0][i] / before[0][i]).toBeCloseTo(x[1][i] / before[1][i], 5);
        }
    });

    it('por debajo del techo no cambia nada', () => {
        const x = scale(music(), 0.5);
        const before = x.map((c) => c.slice());
        expect(limitTruePeak(x, 44100)).toBe(0);
        expect(x).toEqual(before);
    });
});
