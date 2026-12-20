import { activeCut } from '@/components/mixer/end-cut';
import { cutEnd, fadeOutCurve } from '@/lib/mixer/engine';
import { buildMixPlan, type PlanInput } from '@/lib/mixer/export';
import { describe, expect, it } from 'vitest';

const input = (over: Partial<PlanInput> = {}): PlanInput => ({
    tracks: [
        { id: 1, label: 'Voz', stem: 'vocals', original: false },
        { id: 2, label: 'Batería', stem: 'drums', original: false },
    ],
    mix: [1, 2].map((id) => ({ id, volume: 1, muted: false, solo: false })),
    silences: [],
    visibleIds: new Set([1, 2]),
    master: 1,
    duration: 300,
    range: null,
    ...over,
});

describe('corte del final (toda la canción)', () => {
    it('termina en el corte; sin corte o con uno fuera de la canción, en el final real', () => {
        expect(cutEnd(300, { at: 200, fade: 4 })).toBe(200);
        expect(cutEnd(300, null)).toBe(300);
        expect(cutEnd(300, { at: 400, fade: 4 })).toBe(300);
    });

    it('solo vale un corte dentro de la canción (y deja al menos 1 s)', () => {
        expect(activeCut({ at: 200, fade: 4 }, 300)).toEqual({ at: 200, fade: 4 });
        expect(activeCut({ at: null, fade: 4 }, 300)).toBeNull();
        expect(activeCut({ at: 0.5, fade: 4 }, 300)).toBeNull();
        expect(activeCut({ at: 300, fade: 4 }, 300)).toBeNull();
    });

    it('el fundido baja de 1 a 0 (igual potencia) y se puede retomar a mitad', () => {
        const c = fadeOutCurve();
        expect(c[0]).toBeCloseTo(1);
        expect(c[c.length - 1]).toBeCloseTo(0);
        expect(c[128]).toBeGreaterThan(0.69); // a mitad, ~-3 dB: no un bajón brusco
        const half = fadeOutCurve(0.5);
        expect(half[0]).toBeCloseTo(Math.cos(Math.PI / 4));
    });

    it('al exportar la canción entera, todas las pistas terminan en el corte con su fundido', () => {
        const plan = buildMixPlan(input({ end: { at: 200, fade: 4 } }));
        expect(plan.end).toBe(200);
        expect(plan.tracks.map((t) => t.id)).toEqual([1, 2]);
        expect(plan.fade).toEqual({ start: 196, end: 200, from: 0, to: 1 });
    });

    it('un tramo antes del fundido no lleva fundido; uno que lo cruza, la parte que le toca', () => {
        expect(buildMixPlan(input({ end: { at: 200, fade: 4 }, range: { start: 10, end: 100 } })).fade).toBeNull();
        const mid = buildMixPlan(input({ end: { at: 200, fade: 4 }, range: { start: 190, end: 198 } }));
        expect(mid.fade).toEqual({ start: 6, end: 8, from: 0, to: 0.5 });
        const past = buildMixPlan(input({ end: { at: 200, fade: 4 }, range: { start: 150, end: 280 } }));
        expect(past.end).toBe(200);
    });

    it('corte seco (fundido 0): termina en el corte sin fundido', () => {
        const plan = buildMixPlan(input({ end: { at: 200, fade: 0 } }));
        expect(plan.end).toBe(200);
        expect(plan.fade).toBeNull();
    });
});
