import {
    clampCrossfade,
    DEFAULT_SETTINGS,
    initialTracks,
    neighbor,
    nextMix,
    parseSettings,
    playOrder,
    resetShuffle,
    shuffled,
} from '@/lib/mixer/continuous';
import { equalPowerCurve, soundBounds } from '@/lib/mixer/engine';
import { busNeedsLimiter } from '@/lib/mixer/output-bus';
import { describe, expect, it } from 'vitest';

/** Generador pseudoaleatorio fijo (para que el aleatorio sea repetible en las pruebas). */
function seeded(seed: number): () => number {
    let s = seed;
    return () => {
        s = (s * 1664525 + 1013904223) % 4294967296;
        return s / 4294967296;
    };
}

describe('ajustes', () => {
    it('crossfade entre 0 y 12 s, en medios segundos', () => {
        expect(clampCrossfade(-3)).toBe(0);
        expect(clampCrossfade(0)).toBe(0);
        expect(clampCrossfade(6.3)).toBe(6.5);
        expect(clampCrossfade(40)).toBe(12);
        expect(clampCrossfade('x')).toBe(DEFAULT_SETTINGS.crossfade);
    });

    it('lee lo guardado y descarta lo que no vale', () => {
        expect(parseSettings(null)).toEqual(DEFAULT_SETTINGS);
        expect(parseSettings('roto{')).toEqual(DEFAULT_SETTINGS);
        expect(parseSettings('{"enabled":true,"shuffle":true,"repeat":"one","crossfade":0,"keepMix":true}')).toEqual({
            enabled: true,
            shuffle: true,
            repeat: 'one',
            crossfade: 0,
            keepMix: true,
        });
        expect(parseSettings('{"repeat":"siempre","crossfade":99}')).toMatchObject({ repeat: 'off', crossfade: 12 });
    });
});

describe('orden de reproducción', () => {
    const ids = [10, 20, 30, 40];

    it('en orden: siguiente y anterior; al final para o da la vuelta', () => {
        expect(neighbor(ids, 20, 1, 'off')).toBe(30);
        expect(neighbor(ids, 20, -1, 'off')).toBe(10);
        expect(neighbor(ids, 40, 1, 'off')).toBeNull();
        expect(neighbor(ids, 10, -1, 'off')).toBeNull();
        expect(neighbor(ids, 40, 1, 'all')).toBe(10);
        expect(neighbor(ids, 10, -1, 'all')).toBe(40);
        expect(neighbor(ids, 20, 1, 'one')).toBe(20);
        expect(neighbor([10], 10, 1, 'all')).toBeNull(); // sola: no hay otra
        expect(neighbor([], 10, 1, 'all')).toBeNull();
    });

    it('aleatorio: empieza por la actual, contiene todas y se recuerda', () => {
        resetShuffle();
        const order = playOrder(ids, true, 30, seeded(7));
        expect(order[0]).toBe(30);
        expect([...order].sort()).toEqual([...ids].sort());
        // Al pasar a la siguiente, el orden no se vuelve a barajar (Anterior vuelve atrás).
        const next = neighbor(order, 30, 1, 'off')!;
        expect(playOrder(ids, true, next, seeded(99))).toBe(order);
        expect(neighbor(order, next, -1, 'off')).toBe(30);
        // Sin aleatorio: el de la lista.
        expect(playOrder(ids, false, 30)).toEqual(ids);
    });

    it('barajar no pierde ni repite canciones', () => {
        const a = Array.from({ length: 50 }, (_, i) => i);
        const b = shuffled(a, seeded(3));
        expect(b).not.toEqual(a);
        expect([...b].sort((x, y) => x - y)).toEqual(a);
    });
});

describe('mezcla de la siguiente', () => {
    const next = [
        { id: 1, stem: 'vocals', volume: 1, muted: false, solo: false },
        { id: 2, stem: 'guitar_lead', volume: 0.8, muted: false, solo: false },
        { id: 3, stem: 'drums', volume: 0.5, muted: true, solo: false },
    ];

    it('por defecto, cada canción suena con SU mezcla (no hereda el mute de la anterior)', () => {
        expect(nextMix(next, null)).toEqual([
            { id: 1, volume: 1, muted: false, solo: false },
            { id: 2, volume: 0.8, muted: false, solo: false },
            { id: 3, volume: 0.5, muted: true, solo: false },
        ]);
    });

    it('con «mantener mi mezcla», copia por tipo de pista; lo que no existe queda como estaba', () => {
        const current = [
            { stem: 'guitar_lead', volume: 1, muted: true, solo: false },
            { stem: 'vocals', volume: 2, muted: false, solo: false },
            { stem: 'piano', volume: 0, muted: true, solo: false },
        ];
        expect(nextMix(next, current)).toEqual([
            { id: 1, volume: 2, muted: false, solo: false },
            { id: 2, volume: 1, muted: true, solo: false },
            { id: 3, volume: 0.5, muted: true, solo: false },
        ]);
    });

    it('en una canción separada no se descarga el original al precargar', () => {
        const t = [{ original: true }, { original: false }, { original: false }];
        expect(initialTracks(t)).toHaveLength(2);
        expect(initialTracks([{ original: true }])).toHaveLength(1);
    });
});

describe('crossfade y limitador', () => {
    it('igual potencia: la suma de potencias es 1 en todo el fundido', () => {
        const a = equalPowerCurve('in', 101);
        const b = equalPowerCurve('out', 101);
        expect(a[0]).toBeCloseTo(0);
        expect(a[100]).toBeCloseTo(1);
        expect(b[0]).toBeCloseTo(1);
        expect(b[100]).toBeCloseTo(0);
        for (let i = 0; i <= 100; i++) expect(a[i] ** 2 + b[i] ** 2).toBeCloseTo(1, 5);
    });

    it('el limitador actúa con dos canciones sonando a la vez, aunque ninguna tenga refuerzo', () => {
        expect(busNeedsLimiter([{ playing: true, boosted: false }])).toBe(false);
        expect(
            busNeedsLimiter([
                { playing: true, boosted: false },
                { playing: true, boosted: false },
            ]),
        ).toBe(true);
        expect(
            busNeedsLimiter([
                { playing: true, boosted: false },
                { playing: false, boosted: false },
            ]),
        ).toBe(false);
        expect(busNeedsLimiter([{ playing: false, boosted: true }])).toBe(true);
    });
});

describe('dónde empieza y termina la música', () => {
    const FS = 1000;
    const signal = (n: number, from: number, to: number, amp: number) => {
        const x = new Float32Array(n);
        for (let i = from; i < to; i++) x[i] = amp * (i % 2 ? 1 : -1);
        return x;
    };

    it('salta el silencio del principio y del final (por debajo de −45 dBFS)', () => {
        const thr = 10 ** (-45 / 20);
        const quietTail = signal(10_000, 1500, 9000, 0.5);
        for (let i = 9000; i < 10_000; i++) quietTail[i] = 0.001; // −60 dBFS: cuenta como silencio
        expect(soundBounds([quietTail], FS, thr)).toEqual({ start: 1.5, end: 9 });
        // Basta con que suene un canal.
        expect(soundBounds([new Float32Array(10_000), signal(10_000, 200, 300, 0.1)], FS, thr)).toEqual({ start: 0.2, end: 0.3 });
        expect(soundBounds([new Float32Array(100)], FS, thr)).toBeNull();
    });
});
