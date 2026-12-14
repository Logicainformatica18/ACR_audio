/**
 * Mover y redimensionar silencios y zonas activas en el carril de una pista.
 */

export type RegionPart = 'move' | 'start' | 'end';

/** Duración mínima de una región al redimensionarla (s). */
export const MIN_REGION = 0.1;

/**
 * Nueva posición de una región tras arrastrar `dt` segundos:
 * - move: se desplaza entera sin salirse de la canción (conserva su largo);
 * - start / end: mueve ese borde, sin cruzar el otro (mínimo MIN_REGION).
 */
export function regionEdit(r: { start: number; end: number }, part: RegionPart, dt: number, duration: number): { start: number; end: number } {
    const len = r.end - r.start;
    if (part === 'move') {
        const start = Math.min(Math.max(0, r.start + dt), Math.max(0, duration - len));
        return { start, end: start + len };
    }
    if (part === 'start') return { start: Math.min(Math.max(0, r.start + dt), r.end - MIN_REGION), end: r.end };
    return { start: r.start, end: Math.max(Math.min(duration, r.end + dt), r.start + MIN_REGION) };
}
