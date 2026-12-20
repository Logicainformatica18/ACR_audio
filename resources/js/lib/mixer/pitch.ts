import axios from 'axios';
import { useCallback, useEffect, useRef, useState } from 'react';

/** Afinación detectada (A4 de referencia). */
export interface Tuning {
    cents: number;
    hz: number;
    confidence: number | null;
    /** Dentro de ±5 cents: "en 440". */
    in_tune: boolean;
}

export type TuningStatus = 'pending' | 'processing' | 'ready' | 'failed' | 'canceled' | null;

/** Afinación de la canción y estado de su medición (Song::tuningState en el servidor). */
export interface TuningState {
    detected: Tuning | null;
    status: TuningStatus;
    progress: number | null;
    error: string | null;
    in_tune_cents: number;
}

// Igual que el motor de acordes (tools/acordes/acordes.py): sostenidos y bemoles habituales.
export const NOTES = ['C', 'C#', 'D', 'Eb', 'E', 'F', 'F#', 'G', 'Ab', 'A', 'Bb', 'B'] as const;
const PC: Record<string, number> = {
    C: 0,
    'B#': 0,
    'C#': 1,
    Db: 1,
    D: 2,
    'D#': 3,
    Eb: 3,
    E: 4,
    Fb: 4,
    F: 5,
    'E#': 5,
    'F#': 6,
    Gb: 6,
    G: 7,
    'G#': 8,
    Ab: 8,
    A: 9,
    'A#': 10,
    Bb: 10,
    B: 11,
    Cb: 11,
};

const mod12 = (n: number) => ((n % 12) + 12) % 12;

/** Clase de altura (0-11) de una nota ("F#" -> 6), o null. */
export function pitchClass(note: string): number | null {
    return note in PC ? PC[note] : null;
}

/** "B" +2 -> "C#". Las notas que no se reconocen quedan igual. */
export function transposeNote(note: string, semitones: number): string {
    const pc = pitchClass(note);
    return pc === null ? note : NOTES[mod12(pc + semitones)];
}

/**
 * Acorde en notación de guitarrista: "B5" +2 -> "C#5", "F#m7/C#" -1 -> "Fm7/C".
 * "N" (sin acorde) y lo que no se entienda quedan igual.
 */
export function transposeChord(chord: string, semitones: number): string {
    if (!semitones || chord === 'N' || chord === 'X') return chord;
    const m = /^([A-G][#b]?)([^/]*)(?:\/([A-G][#b]?))?$/.exec(chord.trim());
    if (!m) return chord;
    const [, root, quality, bass] = m;
    return transposeNote(root, semitones) + quality + (bass ? '/' + transposeNote(bass, semitones) : '');
}

/** "B menor" +2 -> "C# menor". */
export function transposeKey(key: string | null, semitones: number): string | null {
    if (!key) return key;
    const m = /^([A-G][#b]?)(\s.*)?$/.exec(key.trim());
    if (!m || !semitones) return key;
    return transposeNote(m[1], semitones) + (m[2] ?? '');
}

/** Tónica de una tonalidad ("Eb menor" -> 3). */
export function keyTonic(key: string | null): number | null {
    const m = key ? /^([A-G][#b]?)/.exec(key.trim()) : null;
    return m ? pitchClass(m[1]) : null;
}

// E, A, B, D y G (tonalidades cómodas en guitarra) medio tono abajo.
const HALF_STEP_DOWN_TONICS = new Set([3, 8, 10, 1, 6]); // Eb, Ab, Bb, Db, Gb

/**
 * ¿Parece una canción tocada medio tono abajo (afinación Eb estándar)?
 * La afinación solo ve ±50 cents: medio tono abajo aparece "en 440" pero en
 * otra tonalidad. Se sugiere si la afinación es casi exacta y la tonalidad
 * (o la mayoría de los acordes, por tiempo) cae en Eb, Ab, Bb, Db o Gb.
 */
export function halfStepDownHint(key: string | null, chords: { start: number; end: number; chord: string }[], tuning: Tuning | null): boolean {
    if (tuning && Math.abs(tuning.cents) > 15) return false;
    const tonic = keyTonic(key);
    let total = 0;
    let flat = 0;
    for (const c of chords) {
        const m = /^([A-G][#b]?)/.exec(c.chord);
        const pc = m ? pitchClass(m[1]) : null;
        if (pc === null) continue;
        const d = c.end - c.start;
        total += d;
        if (HALF_STEP_DOWN_TONICS.has(pc)) flat += d;
    }
    if (total > 0) return flat / total >= 0.5 && (tonic === null || HALF_STEP_DOWN_TONICS.has(tonic));
    return tonic !== null && HALF_STEP_DOWN_TONICS.has(tonic);
}

/** "+12 cents", "−3,5 cents" */
export function formatCents(cents: number): string {
    const v = Math.round(cents * 10) / 10;
    const abs = Math.abs(v).toLocaleString('es', { maximumFractionDigits: 1 });
    return `${v > 0 ? '+' : v < 0 ? '−' : ''}${abs} cents`;
}

/** "443,2 Hz" */
export function formatHz(hz: number): string {
    return `${hz.toLocaleString('es', { minimumFractionDigits: 1, maximumFractionDigits: 1 })} Hz`;
}

/** "+2", "−3", "0" */
export function formatSemitones(n: number): string {
    return n > 0 ? `+${n}` : n < 0 ? `−${-n}` : '0';
}

export const tuningBusy = (s: TuningState) => s.status === 'pending' || s.status === 'processing';

function errorMessage(e: unknown, fallback: string): string {
    if (axios.isAxiosError(e)) {
        const data = e.response?.data as { message?: string } | undefined;
        return data?.message ?? fallback;
    }
    return fallback;
}

const POLL_MS = 2000;

/**
 * Afinación de la canción. Medirla va en segundo plano: se consulta el avance
 * cada 2 s solo mientras está en cola o en marcha.
 */
export function useTuning(songId: number, initial: TuningState) {
    const [state, setState] = useState(initial);
    const busy = tuningBusy(state);
    const alive = useRef(true);

    useEffect(() => {
        alive.current = true;
        return () => {
            alive.current = false;
        };
    }, []);

    useEffect(() => {
        if (!busy) return;
        const id = window.setInterval(async () => {
            try {
                const { data } = await axios.get<{ tuning: TuningState }>(route('songs.tuning.show', songId));
                if (alive.current) setState(data.tuning);
            } catch {
                // se reintenta en la siguiente vuelta
            }
        }, POLL_MS);
        return () => window.clearInterval(id);
    }, [busy, songId]);

    const call = useCallback(async (url: string, fallback: string): Promise<string | null> => {
        try {
            const { data } = await axios.post<{ tuning: TuningState }>(url);
            if (alive.current) setState(data.tuning);
            return null;
        } catch (e) {
            return errorMessage(e, fallback);
        }
    }, []);

    const detect = useCallback(() => call(route('songs.tuning.detect', songId), 'No se pudo medir la afinación.'), [call, songId]);
    const cancel = useCallback(() => call(route('songs.tuning.cancel', songId), 'No se pudo cancelar.'), [call, songId]);

    return { state, busy, detect, cancel };
}
