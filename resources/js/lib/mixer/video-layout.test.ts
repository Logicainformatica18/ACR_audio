import { positionLabel } from '@/components/mixer/playlist-panel';
import { cornerStyle, DEFAULT_VIDEO_PREFS, nearestCorner, parseVideoPrefs } from '@/lib/mixer/video-layout';
import { describe, expect, it } from 'vitest';

describe('tamaño y posición del video', () => {
    it('por defecto: pequeño, a la derecha de las pistas, visible', () => {
        expect(parseVideoPrefs(null)).toEqual(DEFAULT_VIDEO_PREFS);
        expect(DEFAULT_VIDEO_PREFS).toEqual({ show: true, size: 'small', floating: false, corner: 'br' });
    });

    it('recuerda lo elegido y descarta valores raros', () => {
        expect(parseVideoPrefs('{"show":false,"size":"medium","floating":true,"corner":"tl"}')).toEqual({
            show: false,
            size: 'medium',
            floating: true,
            corner: 'tl',
        });
        expect(parseVideoPrefs('{"size":"gigante","corner":"centro"}')).toMatchObject({ size: 'small', corner: 'br' });
        expect(parseVideoPrefs('{roto')).toEqual(DEFAULT_VIDEO_PREFS);
    });

    it('al soltar el video flotante va a la esquina más cercana', () => {
        expect(nearestCorner(100, 100, 1920, 1080)).toBe('tl');
        expect(nearestCorner(1800, 100, 1920, 1080)).toBe('tr');
        expect(nearestCorner(100, 1000, 1920, 1080)).toBe('bl');
        expect(nearestCorner(1500, 900, 1920, 1080)).toBe('br');
        expect(cornerStyle('br')).toEqual({ bottom: 16, right: 16 });
        expect(cornerStyle('tl')).toEqual({ top: 76, left: 16 });
    });
});

describe('botón de la lista', () => {
    it('«Lista (1 de 11)» según el orden de reproducción', () => {
        const order = [5, 9, 2, 7, 1, 3, 4, 6, 8, 10, 11];
        expect(positionLabel(order, 5)).toBe('1 de 11');
        expect(positionLabel(order, 7)).toBe('4 de 11');
    });
});
