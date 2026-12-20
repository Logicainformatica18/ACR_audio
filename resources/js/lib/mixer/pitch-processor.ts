/**
 * Procesador de AudioWorklet del cambio de tono (se carga con
 * `audioWorklet.addModule`; Vite lo empaqueta aparte con SoundTouch dentro).
 * Parámetro `pitch`: relación de frecuencias (1 = tono original).
 */
import { RealtimeShifter } from './realtime-shifter';

// Globales del hilo de audio (no están en los tipos del DOM).
declare const sampleRate: number;
declare class AudioWorkletProcessor {
    readonly port: MessagePort;
}
declare function registerProcessor(name: string, ctor: unknown): void;

// El mismo nombre que usa PitchStage (pitch-shift.ts).
const PITCH_PROCESSOR = 'acr-pitch';

class PitchProcessor extends AudioWorkletProcessor {
    static get parameterDescriptors() {
        return [{ name: 'pitch', defaultValue: 1, minValue: 0.25, maxValue: 4, automationRate: 'k-rate' }];
    }

    private readonly shifter = new RealtimeShifter(sampleRate);
    private silent: Float32Array | null = null;

    process(inputs: Float32Array[][], outputs: Float32Array[][], parameters: Record<string, Float32Array>): boolean {
        const output = outputs[0];
        if (!output?.[0]) return true;
        const n = output[0].length;
        const input = inputs[0];
        if (!this.silent || this.silent.length !== n) this.silent = new Float32Array(n);
        // Sin entrada conectada (o sin sonido), sigue con silencio: el colchón no se pierde.
        const inL = input?.[0] ?? this.silent;
        const inR = input?.[1] ?? inL;
        this.shifter.setPitch(parameters.pitch[0]);
        this.shifter.process(inL, inR, output[0], output[1] ?? new Float32Array(n));
        return true;
    }
}

registerProcessor(PITCH_PROCESSOR, PitchProcessor);
