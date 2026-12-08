/**
 * Video de YouTube (sin audio) sincronizado con el mezclador.
 *
 * El reloj del AUDIO manda: en cada fotograma se compara la posición del video
 * con la del audio (restando la latencia de salida, lo que tarda el sonido en
 * llegar a los altavoces) y se corrige:
 *   - más de 0,5 s de diferencia (salto, pausa, cambio de canción): salto exacto;
 *   - más de ~50 ms: se acelera o frena el video un poco hasta alcanzarlo (no se nota);
 *   - menos de 15 ms: velocidad normal otra vez.
 */

/** Diferencia (s) a partir de la cual se corrige. */
export const SYNC_TOLERANCE = 0.05;
/** Diferencia (s) a partir de la cual se salta en vez de ajustar la velocidad. */
export const HARD_SEEK = 0.5;
/** Por debajo de esto se deja de corregir (para no oscilar). */
export const SYNC_SETTLED = 0.015;
/** Corrección máxima de velocidad (±10 %). */
export const MAX_RATE_DELTA = 0.1;

/**
 * Qué hacer con un desfase `drift` = posición del video − posición del audio (s).
 * `correcting`: si ya se estaba corrigiendo (se sigue hasta bajar de SYNC_SETTLED).
 */
export function syncAction(drift: number, correcting: boolean): { seek: boolean; rate: number; correcting: boolean } {
    const a = Math.abs(drift);
    if (a > HARD_SEEK) return { seek: true, rate: 1, correcting: false };
    if (a > SYNC_TOLERANCE || (correcting && a > SYNC_SETTLED)) {
        // Video adelantado (drift > 0): más lento; atrasado: más rápido. Proporcional, con tope.
        const delta = Math.max(-MAX_RATE_DELTA, Math.min(MAX_RATE_DELTA, drift * 0.5));
        return { seek: false, rate: 1 - delta, correcting: true };
    }
    return { seek: false, rate: 1, correcting: false };
}

/** Lo que el sincronizador usa del elemento <video> (para poder probarlo sin navegador). */
export type VideoLike = Pick<HTMLVideoElement, 'currentTime' | 'duration' | 'paused' | 'seeking' | 'readyState' | 'playbackRate' | 'pause'> & {
    play(): Promise<void> | void;
};

export class VideoSync {
    private correcting = false;

    constructor(
        readonly video: VideoLike,
        /** Latencia de salida del audio (s); se consulta en cada fotograma. */
        private latency: () => number = () => 0,
    ) {}

    /** Llamar en cada fotograma (y tras pausar o saltar) con la posición y el estado del audio. */
    update(audioPos: number, playing: boolean): void {
        const v = this.video;
        if (v.readyState < 1) return; // aún sin metadatos
        const target = Math.max(0, audioPos - (playing ? this.latency() : 0));
        const end = Number.isFinite(v.duration) ? v.duration : Infinity;

        if (target >= end - 0.05) {
            // El video es más corto que el audio: se queda en el último fotograma.
            if (!v.paused) v.pause();
            return;
        }
        if (!playing) {
            if (!v.paused) v.pause();
            this.setRate(1);
            this.correcting = false;
            if (!v.seeking && Math.abs(v.currentTime - target) > 0.04) v.currentTime = target;
            return;
        }
        if (v.paused) {
            v.currentTime = target;
            this.setRate(1);
            this.correcting = false;
            const p = v.play();
            if (p && typeof (p as Promise<void>).catch === 'function') (p as Promise<void>).catch(() => {});
            return;
        }
        if (v.seeking) return;
        const a = syncAction(v.currentTime - target, this.correcting);
        this.correcting = a.correcting;
        if (a.seek) {
            v.currentTime = target + 0.03; // el salto tarda un poco: se apunta algo por delante
            this.setRate(1);
        } else {
            this.setRate(a.rate);
        }
    }

    private setRate(r: number): void {
        if (Math.abs(this.video.playbackRate - r) > 0.001) this.video.playbackRate = r;
    }
}
