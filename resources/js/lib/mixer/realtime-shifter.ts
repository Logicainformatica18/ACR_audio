/**
 * Cambio de tono en tiempo real con el núcleo de SoundTouch (@soundtouchjs/core,
 * MPL-2.0), pensado para bloques de 128 muestras (AudioWorklet).
 *
 * El procesador que trae @soundtouchjs/audio-worklet se queda sin audio cada
 * tanto (devuelve silencio: un clic) y al cruzar el tono original reordena sus
 * etapas y pierde lo que tenía dentro. Aquí:
 * - las etapas van siempre en el mismo orden (estirar -> remuestrear);
 * - se guarda un colchón de audio antes de empezar a sonar;
 * - el colchón se mantiene en su nivel con un ajuste mínimo del tempo
 *   (como mucho ±2 % durante un instante, sin tocar el tono): en promedio la
 *   velocidad es exactamente la original.
 */
import { SoundTouch } from '@soundtouchjs/core';

/** Muestras guardadas antes de empezar a sonar. */
export const SHIFTER_PRIME = 6144;
/** Nivel del colchón que se mantiene mientras suena. */
export const SHIFTER_TARGET = 8192;
/** Retardo total medido (colchón + SoundTouch), en segundos a 44,1/48 kHz. Se compensa en el video. */
export const SHIFTER_LATENCY = 0.27;

/** Partes internas de SoundTouch que se reordenan (estables en la versión fijada, 2.1.1). */
interface Internals {
    _inputBuffer: Buffer;
    _intermediateBuffer: Buffer;
    _outputBuffer: Buffer;
    stretch: { inputBuffer: Buffer; outputBuffer: Buffer; tempo: number; process(): void; clear(): void };
    transposer: { inputBuffer: Buffer; outputBuffer: Buffer; rate: number; process(): void; clear(): void };
}
interface Buffer {
    frameCount: number;
    putSamples(samples: Float32Array, position: number, numFrames: number): void;
    extract(target: Float32Array, position: number, numFrames: number): void;
    receive(numFrames: number): void;
    clear(): void;
}

export class RealtimeShifter {
    private readonly st: Internals;
    private pitch = 1;
    /** Corrección de tempo para mantener el colchón (1 = nada). */
    private drift = 1;
    private level = SHIFTER_TARGET;
    private started = false;
    private inBuf = new Float32Array(256);
    private outBuf = new Float32Array(256);
    /** Veces que se quedó sin audio (para las pruebas). */
    underruns = 0;

    constructor(private readonly sampleRate: number) {
        const st = new SoundTouch({ sampleRate }) as unknown as Internals;
        st.stretch.inputBuffer = st._inputBuffer;
        st.stretch.outputBuffer = st._intermediateBuffer;
        st.transposer.inputBuffer = st._intermediateBuffer;
        st.transposer.outputBuffer = st._outputBuffer;
        this.st = st;
        this.apply();
    }

    /** Relación de frecuencias (1 = tono original). */
    setPitch(ratio: number): void {
        if (ratio > 0 && ratio !== this.pitch) {
            this.pitch = ratio;
            this.apply();
        }
    }

    /** Audio en el colchón (muestras). */
    get buffered(): number {
        return this.st._outputBuffer.frameCount;
    }

    /** Procesa un bloque: entra lo que suena ahora, sale lo de hace ~0,27 s con el tono cambiado. */
    process(inL: Float32Array, inR: Float32Array, outL: Float32Array, outR: Float32Array): void {
        const n = inL.length;
        if (this.inBuf.length < n * 2) {
            this.inBuf = new Float32Array(n * 2);
            this.outBuf = new Float32Array(n * 2);
        }
        const ib = this.inBuf;
        for (let i = 0; i < n; i++) {
            ib[2 * i] = inL[i];
            ib[2 * i + 1] = inR[i];
        }
        this.st._inputBuffer.putSamples(ib, 0, n);
        this.st.stretch.process();
        this.st.transposer.process();

        const out = this.st._outputBuffer;
        if (!this.started) {
            if (out.frameCount < SHIFTER_PRIME + n) {
                outL.fill(0);
                outR.fill(0);
                return;
            }
            this.started = true;
            this.level = out.frameCount;
        }
        const take = Math.min(out.frameCount, n);
        const ob = this.outBuf;
        out.extract(ob, 0, take);
        out.receive(take);
        for (let i = 0; i < take; i++) {
            outL[i] = ob[2 * i];
            outR[i] = ob[2 * i + 1];
        }
        if (take < n) {
            // No debería pasar: se rellena con silencio y se vuelve a llenar el colchón.
            outL.fill(0, take);
            outR.fill(0, take);
            this.underruns++;
            this.started = false;
        }

        // Nivel promedio (~0,3 s): si sobra audio, se consume un poco más rápido; si falta, un poco más lento.
        this.level += (out.frameCount - this.level) * Math.min(1, n / (this.sampleRate * 0.3));
        const dev = Math.max(-0.02, Math.min(0.02, ((this.level - SHIFTER_TARGET) / SHIFTER_TARGET) * 0.15));
        if (Math.abs(1 + dev - this.drift) > 0.0005) {
            this.drift = 1 + dev;
            this.apply();
        }
    }

    /** Vacía todo (al saltar a otro punto): vuelve a llenar el colchón. */
    clear(): void {
        this.st.stretch.clear();
        this.st.transposer.clear();
        this.st._inputBuffer.clear();
        this.st._intermediateBuffer.clear();
        this.st._outputBuffer.clear();
        this.started = false;
        this.drift = 1;
        this.level = SHIFTER_TARGET;
        this.apply();
    }

    private apply(): void {
        this.st.stretch.tempo = this.drift / this.pitch;
        this.st.transposer.rate = this.pitch;
    }
}
