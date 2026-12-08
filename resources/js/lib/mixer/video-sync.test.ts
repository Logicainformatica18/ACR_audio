import { HARD_SEEK, MAX_RATE_DELTA, syncAction, VideoSync, type VideoLike } from '@/lib/mixer/video-sync';
import { describe, expect, it } from 'vitest';

/** <video> falso: solo lo que usa el sincronizador. */
function fakeVideo(over: Partial<VideoLike> = {}): VideoLike & { plays: number } {
    const v = {
        currentTime: 0,
        duration: 200,
        paused: true,
        seeking: false,
        readyState: 4,
        playbackRate: 1,
        plays: 0,
        pause() {
            v.paused = true;
        },
        play() {
            v.paused = false;
            v.plays++;
            return Promise.resolve();
        },
        ...over,
    };
    return v as VideoLike & { plays: number };
}

describe('desfase entre video y audio', () => {
    it('menos de 50 ms: no se toca', () => {
        expect(syncAction(0.03, false)).toEqual({ seek: false, rate: 1, correcting: false });
        expect(syncAction(-0.049, false)).toEqual({ seek: false, rate: 1, correcting: false });
    });

    it('más de 50 ms: ajusta la velocidad (adelantado = más lento) hasta bajar de 15 ms', () => {
        const ahead = syncAction(0.1, false);
        expect(ahead.seek).toBe(false);
        expect(ahead.rate).toBeLessThan(1);
        expect(syncAction(-0.1, false).rate).toBeGreaterThan(1);
        expect(syncAction(0.03, true).correcting).toBe(true); // sigue corrigiendo
        expect(syncAction(0.01, true)).toEqual({ seek: false, rate: 1, correcting: false });
        expect(Math.abs(1 - syncAction(0.45, false).rate)).toBeLessThanOrEqual(MAX_RATE_DELTA);
    });

    it('más de medio segundo: salta', () => {
        expect(syncAction(HARD_SEEK + 0.01, false).seek).toBe(true);
        expect(syncAction(-3, true).seek).toBe(true);
    });
});

describe('VideoSync: el reloj del audio manda', () => {
    it('play, pausa y salto mueven el video', () => {
        const v = fakeVideo();
        const s = new VideoSync(v);
        s.update(10, true); // empieza a sonar en 10 s
        expect(v.paused).toBe(false);
        expect(v.currentTime).toBe(10);
        s.update(42, true); // salto mientras suena
        expect(v.currentTime).toBeCloseTo(42.03);
        s.update(42.5, false); // pausa
        expect(v.paused).toBe(true);
        expect(v.currentTime).toBe(42.5);
        s.update(5, false); // salto en pausa
        expect(v.currentTime).toBe(5);
    });

    it('resta la latencia de salida del audio y se queda quieto si el video es más corto', () => {
        const v = fakeVideo({ paused: false, currentTime: 9.9 });
        const s = new VideoSync(v, () => 0.1);
        s.update(10, true);
        expect(v.playbackRate).toBe(1); // 9,9 = 10 − 0,1: en hora
        const short = fakeVideo({ paused: false, duration: 30 });
        new VideoSync(short).update(31, true);
        expect(short.paused).toBe(true);
    });

    it('sin metadatos todavía no hace nada', () => {
        const v = fakeVideo({ readyState: 0 });
        new VideoSync(v).update(10, true);
        expect(v.plays).toBe(0);
    });
});
