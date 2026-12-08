/**
 * Cómo se ve el video en el mezclador (se recuerda en este navegador):
 * - pequeño (unos 380 px) o mediano (unos 640 px), a la derecha de las pistas;
 * - flotante: encima de todo, en una esquina, y se arrastra a otra;
 * - oculto.
 * En pantallas angostas va arriba de las pistas, con un 25 % de la altura como máximo.
 */

export type VideoSize = 'small' | 'medium';
export type Corner = 'tl' | 'tr' | 'bl' | 'br';

export interface VideoPrefs {
    show: boolean;
    size: VideoSize;
    floating: boolean;
    corner: Corner;
}

export const DEFAULT_VIDEO_PREFS: VideoPrefs = { show: true, size: 'small', floating: false, corner: 'br' };

const KEY = 'acr.mixer.videoLayout';
const CORNERS: Corner[] = ['tl', 'tr', 'bl', 'br'];

export function parseVideoPrefs(raw: string | null): VideoPrefs {
    try {
        const v = JSON.parse(raw ?? '{}') as Partial<VideoPrefs>;
        return {
            show: v.show !== false,
            size: v.size === 'medium' ? 'medium' : 'small',
            floating: v.floating === true,
            corner: CORNERS.includes(v.corner as Corner) ? (v.corner as Corner) : 'br',
        };
    } catch {
        return { ...DEFAULT_VIDEO_PREFS };
    }
}

export function readVideoPrefs(): VideoPrefs {
    try {
        // Antes solo se guardaba si estaba oculto (acr.mixer.video = '0').
        const prefs = parseVideoPrefs(window.localStorage.getItem(KEY));
        if (window.localStorage.getItem(KEY) === null && window.localStorage.getItem('acr.mixer.video') === '0') prefs.show = false;
        return prefs;
    } catch {
        return { ...DEFAULT_VIDEO_PREFS };
    }
}

export function saveVideoPrefs(p: VideoPrefs): void {
    try {
        window.localStorage.setItem(KEY, JSON.stringify(p));
    } catch {
        /* sin almacenamiento: solo dura esta visita */
    }
}

/** Esquina más cercana al centro del video flotante al soltarlo. */
export function nearestCorner(cx: number, cy: number, width: number, height: number): Corner {
    return `${cy < height / 2 ? 't' : 'b'}${cx < width / 2 ? 'l' : 'r'}` as Corner;
}

/** Posición fija de cada esquina (deja libre la cabecera de la app arriba). */
export function cornerStyle(c: Corner): { top?: number; bottom?: number; left?: number; right?: number } {
    const margin = 16;
    const top = 76;
    return {
        ...(c[0] === 't' ? { top } : { bottom: margin }),
        ...(c[1] === 'l' ? { left: margin } : { right: margin }),
    };
}
