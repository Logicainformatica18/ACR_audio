import { nextMix } from '@/lib/mixer/continuous';
import { effectiveSilences, mergedSilences, type Silence } from '@/lib/mixer/engine';
import { buildMixPlan } from '@/lib/mixer/export';
import { MIN_REGION, regionEdit } from '@/lib/mixer/regions';
import { CLICK_DELAY, clickGate, isDrag } from '@/lib/mixer/video-click';
import { describe, expect, it } from 'vitest';

let k = 0;
const sil = (trackId: number, start: number, end: number): Silence => ({ key: k++, trackId, start, end });
const zone = (trackId: number, start: number, end: number): Silence => ({ key: k++, trackId, start, end, kind: 'zone' });

describe('zonas activas → tramos en silencio', () => {
    it('sin zonas, solo los silencios (la pista nunca se silencia entera)', () => {
        expect(effectiveSilences([sil(1, 10, 12)], 1, 100)).toEqual([{ start: 10, end: 12 }]);
        expect(effectiveSilences([], 1, 100)).toEqual([]);
    });

    it('con zonas, se silencia todo lo de fuera (solo suenan los solos)', () => {
        const list = [zone(1, 60, 90), zone(1, 150, 170)];
        expect(effectiveSilences(list, 1, 200)).toEqual([
            { start: 0, end: 60 },
            { start: 90, end: 150 },
            { start: 170, end: 200 },
        ]);
    });

    it('un silencio dentro de una zona gana', () => {
        const list = [zone(1, 60, 90), sil(1, 70, 72)];
        expect(effectiveSilences(list, 1, 200)).toEqual([
            { start: 0, end: 60 },
            { start: 70, end: 72 },
            { start: 90, end: 200 },
        ]);
    });

    it('zonas solapadas se unen; zonas en los bordes no dejan huecos vacíos', () => {
        expect(effectiveSilences([zone(1, 0, 30), zone(1, 20, 50), zone(1, 80, 200)], 1, 200)).toEqual([{ start: 50, end: 80 }]);
    });

    it('con las zonas apagadas suena completa (salvo sus silencios); las zonas no cuentan como silencios', () => {
        const list = [zone(1, 60, 90), sil(1, 5, 6)];
        expect(effectiveSilences(list, 1, 200, true)).toEqual([{ start: 5, end: 6 }]);
        expect(mergedSilences(list, 1)).toEqual([{ start: 5, end: 6 }]);
    });

    it('cada pista con lo suyo', () => {
        const list = [zone(1, 60, 90), sil(2, 1, 2)];
        expect(effectiveSilences(list, 2, 200)).toEqual([{ start: 1, end: 2 }]);
    });

    it('la exportación aplica las zonas igual que el reproductor', () => {
        const plan = buildMixPlan({
            tracks: [{ id: 1, label: 'Solista', stem: 'guitar_lead', original: false }],
            mix: [{ id: 1, volume: 1, muted: false, solo: false }],
            silences: [zone(1, 60, 90)],
            visibleIds: new Set([1]),
            master: 1,
            duration: 200,
            range: { start: 50, end: 100 },
        });
        // Relativo al inicio del tramo (50 s): suena de 10 a 40.
        expect(plan.tracks[0].regions).toEqual([
            { start: 0, end: 10 },
            { start: 40, end: 50 },
        ]);
    });
});

describe('mover y redimensionar', () => {
    const r = { start: 10, end: 20 };
    it('mover conserva el largo y no se sale de la canción', () => {
        expect(regionEdit(r, 'move', 5, 100)).toEqual({ start: 15, end: 25 });
        expect(regionEdit(r, 'move', -50, 100)).toEqual({ start: 0, end: 10 });
        expect(regionEdit(r, 'move', 500, 100)).toEqual({ start: 90, end: 100 });
    });
    it('los bordes no se cruzan ni salen de la canción', () => {
        expect(regionEdit(r, 'start', -3, 100)).toEqual({ start: 7, end: 20 });
        expect(regionEdit(r, 'start', 50, 100)).toEqual({ start: 20 - MIN_REGION, end: 20 });
        expect(regionEdit(r, 'end', 500, 100)).toEqual({ start: 10, end: 100 });
        expect(regionEdit(r, 'end', -50, 100)).toEqual({ start: 10, end: 10 + MIN_REGION });
    });
});

describe('mantener mi mezcla', () => {
    it('no copia el modo ni el interruptor de las zonas: quedan los de la canción siguiente', () => {
        const target = [{ id: 7, stem: 'guitar_lead', volume: 1, muted: false, solo: false, mode: 'silence' as const }];
        const from = [{ stem: 'guitar_lead', volume: 0.5, muted: true, solo: false }];
        expect(nextMix(target, from)).toEqual([{ id: 7, volume: 0.5, muted: true, solo: false, mode: 'silence' }]);
    });
});

describe('clic sobre el video', () => {
    function fakeTimers() {
        let fn: (() => void) | null = null;
        return {
            timers: {
                set: (f: () => void, ms: number) => {
                    expect(ms).toBe(CLICK_DELAY);
                    fn = f;
                    return 1;
                },
                clear: () => {
                    fn = null;
                },
            },
            fire: () => fn?.(),
        };
    }

    it('un clic reproduce/pausa tras la espera', () => {
        const t = fakeTimers();
        const calls: string[] = [];
        const g = clickGate(
            () => calls.push('play'),
            () => calls.push('full'),
            t.timers,
        );
        g.click();
        expect(calls).toEqual([]);
        t.fire();
        expect(calls).toEqual(['play']);
    });

    it('doble clic = pantalla completa, sin tocar la reproducción', () => {
        const t = fakeTimers();
        const calls: string[] = [];
        const g = clickGate(
            () => calls.push('play'),
            () => calls.push('full'),
            t.timers,
        );
        g.click();
        g.click();
        t.fire();
        expect(calls).toEqual(['full']);
    });

    it('moverse más de 5 px es arrastrar (video flotante), no clic', () => {
        expect(isDrag(3, 3)).toBe(false);
        expect(isDrag(6, 0)).toBe(true);
    });
});
