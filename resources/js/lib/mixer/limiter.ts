/**
 * Refuerzo de volumen (hasta +12 dB por pista) y limitador en la salida.
 *
 * - Reproductor: el compresor del navegador (DynamicsCompressorNode) hecho
 *   limitador (umbral -2 dB, ratio 20, ataque 0). Solo actúa si alguna pista
 *   pasa de 0 dB; si no, queda en ratio 1 y no cambia nada. (Un AudioWorklet
 *   propio necesitaría https: la app se sirve por http://….test.)
 * - Exportación: lo mismo que se oye y, encima, `limitTruePeak`: el limitador de
 *   pico real de tools/separador/volumen.py (sobremuestreo x4, anticipación de
 *   5 ms, liberación de 100 ms), que garantiza -1 dBTP sin recortar la onda.
 */

export const BOOST_MAX_DB = 12;
export const MAX_VOLUME = 10 ** (BOOST_MAX_DB / 20); // ≈ 3,981
export const CEILING_DB = -1;

/** ¿Hay alguna pista por encima de 0 dB (refuerzo)? Entonces actúa el limitador. */
export function needsLimiter(volumes: number[]): boolean {
    return volumes.some((v) => v > 1.0005);
}

/**
 * Deslizador de volumen: 0 a 1 = 0-100 % (como antes) y 1 a 2 = 0 a +12 dB.
 * Así la parte de siempre no cambia de escala y el refuerzo se mueve en dB.
 */
export const SLIDER_MAX = 2;

export function sliderToVolume(s: number): number {
    if (s <= 1) return Math.max(0, s);
    return 10 ** (((Math.min(s, SLIDER_MAX) - 1) * BOOST_MAX_DB) / 20);
}

export function volumeToSlider(v: number): number {
    if (v <= 1) return Math.max(0, v);
    return Math.min(SLIDER_MAX, 1 + (20 * Math.log10(v)) / BOOST_MAX_DB);
}

/** "75%" o "+6,0 dB" */
export function volumeLabel(v: number): string {
    if (v <= 1.0005) return `${Math.round(v * 100)}%`;
    return `+${(20 * Math.log10(v)).toFixed(1).replace('.', ',')} dB`;
}

// ------------------------------------------------------------------ reproductor
/**
 * Ganancia que el compresor del navegador añade por su cuenta («makeup gain»,
 * especificación de Web Audio: (1 / curva(1,0))^0,6). Se compensa con un
 * GainNode detrás para que por debajo del umbral todo quede igual.
 */
export function compressorMakeup(thresholdDb: number, ratio: number): number {
    const fullRange = 10 ** ((thresholdDb + (0 - thresholdDb) / ratio) / 20);
    return (1 / fullRange) ** 0.6;
}

export interface LimiterNodes {
    compressor: Pick<DynamicsCompressorNode, 'threshold' | 'knee' | 'ratio' | 'attack' | 'release'>;
    makeupCompensation: Pick<GainNode, 'gain'>;
}

/**
 * Umbral del compresor en el reproductor. Con ratio 20 el exceso pasa en 1/20:
 * medido en Chrome, +12 dB de entrada salen a unos -1 dBFS con -2 dB de umbral
 * (con -1 dB salían a -0,1). El -1 dBTP exacto lo garantiza la exportación.
 */
export const PLAYBACK_THRESHOLD_DB = -2;

/** Activa (limitador) o desactiva (ratio 1: transparente) el compresor. */
export function setLimiter(nodes: LimiterNodes, on: boolean): void {
    const { compressor: c, makeupCompensation: g } = nodes;
    const threshold = on ? PLAYBACK_THRESHOLD_DB : 0;
    const ratio = on ? 20 : 1;
    c.threshold.value = threshold;
    c.knee.value = 0;
    c.ratio.value = ratio;
    c.attack.value = 0;
    c.release.value = 0.1;
    g.gain.value = 1 / compressorMakeup(threshold, ratio);
}

// ------------------------------------------------------------------ pico real
const TAPS = 16; // coeficientes por fase del interpolador

function besselI0(x: number): number {
    let sum = 1;
    let term = 1;
    for (let k = 1; k < 30; k++) {
        term *= (x / (2 * k)) ** 2;
        sum += term;
    }
    return sum;
}

/** Interpoladores (sinc con ventana de Kaiser) para las posiciones p/factor entre muestras. */
function interpolators(factor: number): Float64Array[] {
    const beta = 7;
    const half = TAPS / 2;
    const out: Float64Array[] = [];
    for (let p = 1; p < factor; p++) {
        const frac = p / factor;
        const h = new Float64Array(TAPS);
        let sum = 0;
        for (let k = 0; k < TAPS; k++) {
            const t = k - (half - 1) - frac; // muestras de n-(half-1) a n+half
            const sinc = t === 0 ? 1 : Math.sin(Math.PI * t) / (Math.PI * t);
            const r = t / (half + 0.5);
            const w = Math.abs(r) >= 1 ? 0 : besselI0(beta * Math.sqrt(1 - r * r)) / besselI0(beta);
            h[k] = sinc * w;
            sum += h[k];
        }
        for (let k = 0; k < TAPS; k++) h[k] /= sum;
        out.push(h);
    }
    return out;
}

/**
 * Pico real alrededor de cada muestra (máximo de todos los canales, contando los
 * valores entre la muestra anterior y la siguiente, sobremuestreados xfactor).
 * Entre muestras solo se interpola donde alguna de las dos pasa de `from`: un pico
 * entre muestras no supera en más de unos 3 dB a sus vecinas en audio real.
 */
export function truePeakEnvelope(channels: Float32Array[], factor = 4, from = 0): Float32Array {
    if (factor < 4) throw new Error('El pico real necesita sobremuestrear al menos x4.');
    const n = channels[0]?.length ?? 0;
    const env = new Float32Array(n);
    const hs = interpolators(factor);
    const half = TAPS / 2;
    for (const x of channels) {
        for (let i = 0; i < n; i++) {
            const a = Math.abs(x[i]);
            if (a > env[i]) env[i] = a;
            if (i + 1 >= n) continue;
            if (Math.max(a, Math.abs(x[i + 1])) < from) continue;
            let m = 0;
            for (const h of hs) {
                let y = 0;
                for (let k = 0; k < TAPS; k++) {
                    const j = i - (half - 1) + k;
                    if (j >= 0 && j < n) y += x[j] * h[k];
                }
                const ay = Math.abs(y);
                if (ay > m) m = ay;
            }
            // lo que hay entre i e i+1 cuenta para las dos muestras
            if (m > env[i]) env[i] = m;
            if (m > env[i + 1]) env[i + 1] = m;
        }
    }
    return env;
}

export function truePeakDb(channels: Float32Array[], factor = 4, from = 0): number {
    let peak = 0;
    for (const v of truePeakEnvelope(channels, factor, from)) if (v > peak) peak = v;
    return peak > 0 ? 20 * Math.log10(peak) : -Infinity;
}

// ------------------------------------------------------------------ limitador
/**
 * Limita en el sitio el pico real a `ceilingDb`. Devuelve la reducción máxima (dB).
 * La ganancia baja ANTES de cada pico (anticipación) y vuelve despacio: la onda
 * nunca se recorta. Los canales comparten ganancia (la imagen estéreo no se mueve).
 */
export function limitTruePeak(
    channels: Float32Array[],
    sampleRate: number,
    { ceilingDb = CEILING_DB, lookaheadMs = 5, releaseMs = 100 } = {},
): number {
    const n = channels[0]?.length ?? 0;
    if (!n) return 0;
    const ceiling = 10 ** (ceilingDb / 20);
    const env = truePeakEnvelope(channels, 4, ceiling * 10 ** (-6 / 20));
    let needed = false;
    for (let i = 0; i < n; i++) if (env[i] > ceiling) needed = true;
    if (!needed) return 0;

    const L = Math.max(2, Math.round((lookaheadMs * sampleRate) / 1000));
    const required = new Float32Array(n);
    for (let i = 0; i < n; i++) required[i] = env[i] > ceiling ? ceiling / env[i] : 1;

    // mínimo de required[i .. i+L] (cola monótona)
    const ahead = new Float32Array(n);
    const q = new Int32Array(n + L + 1);
    let head = 0;
    let tail = 0;
    for (let j = 0; j < n + L; j++) {
        if (j < n) {
            while (tail > head && required[q[tail - 1]] >= required[j]) tail--;
            q[tail++] = j;
        }
        const i = j - L;
        if (i >= 0) {
            while (q[head] < i) head++;
            ahead[i] = required[q[head]];
        }
    }

    // liberación exponencial sobre la atenuación y media de L+1 muestras hacia atrás
    const c = Math.exp(-1 / ((releaseMs / 1000) * sampleRate));
    const released = new Float64Array(n);
    let d = 0;
    for (let i = 0; i < n; i++) {
        d = Math.max(-Math.log(ahead[i]), d * c);
        released[i] = Math.exp(-d);
    }
    // gain[i] = media(released[i-L .. i]); antes del inicio cuenta como released[0]
    const gain = new Float32Array(n);
    let sum = released[0] * (L + 1);
    let minGain = 1;
    for (let i = 0; i < n; i++) {
        if (i > 0) sum += released[i] - released[Math.max(0, i - L - 1)];
        gain[i] = sum / (L + 1);
        if (gain[i] < minGain) minGain = gain[i];
    }
    for (const x of channels) for (let i = 0; i < n; i++) x[i] *= gain[i];

    // Seguridad: x4 puede leer algo bajo entre muestras (más con muchos agudos), así
    // que se vuelve a medir con x16 cerca de los picos y, si sobra, se baja todo lo justo.
    let reduction = -20 * Math.log10(minGain);
    for (let k = 0; k < 3; k++) {
        const peak = truePeakDb(channels, 16, ceiling * 10 ** (-6 / 20));
        if (peak <= ceilingDb + 0.001) break;
        const fix = 10 ** ((ceilingDb - peak - 0.002) / 20);
        for (const x of channels) for (let i = 0; i < n; i++) x[i] *= fix;
        reduction += peak - ceilingDb + 0.002;
    }
    return reduction;
}
