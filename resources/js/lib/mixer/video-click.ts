/**
 * Clic sobre el video: un clic = reproducir/pausar; doble clic = pantalla
 * completa. El clic simple espera CLICK_DELAY por si llega el segundo, así el
 * doble clic no detiene y vuelve a arrancar el audio.
 */

export const CLICK_DELAY = 250;
/** Más de esto (px) desde que se pulsó es arrastrar (video flotante), no clic. */
export const DRAG_THRESHOLD = 5;
/** Cuánto se ve ⏸ al mover el mouse durante la reproducción (ms). */
export const HINT_MS = 2000;

export const isDrag = (dx: number, dy: number) => Math.hypot(dx, dy) > DRAG_THRESHOLD;

interface Timers {
    set: (fn: () => void, ms: number) => number;
    clear: (id: number) => void;
}

export function clickGate(
    onSingle: () => void,
    onDouble: () => void,
    timers: Timers = { set: (fn, ms) => window.setTimeout(fn, ms), clear: (id) => window.clearTimeout(id) },
    delay = CLICK_DELAY,
) {
    let pending: number | null = null;
    return {
        click() {
            if (pending !== null) {
                timers.clear(pending);
                pending = null;
                onDouble();
                return;
            }
            pending = timers.set(() => {
                pending = null;
                onSingle();
            }, delay);
        },
        cancel() {
            if (pending !== null) timers.clear(pending);
            pending = null;
        },
    };
}
