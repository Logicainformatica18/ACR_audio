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

export type PitchStatus = 'pending' | 'processing' | 'ready' | 'failed' | 'canceled' | null;

/** Estado del cambio de tono (Song::pitchState en el servidor). */
export interface PitchState {
    tuning: Tuning | null;
    /** Lo último que se pidió (puede estar procesándose). */
    semitones: number;
    fix: boolean;
    stems: string[];
    available_stems: string[];
    action: 'detect' | 'transpose' | null;
    status: PitchStatus;
    progress: number | null;
    error: string | null;
    /** La versión que está sonando (null = tono original). */
    version: string | null;
    active_semitones: number;
    active_fix: boolean;
    /** "+2st_440" */
    label: string | null;
    verify_cents: number | null;
    rubberband: boolean;
    max_semitones: number;
    warn_semitones: number;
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

export const pitchBusy = (s: PitchState) => s.status === 'pending' || s.status === 'processing';

function errorMessage(e: unknown, fallback: string): string {
    if (axios.isAxiosError(e)) {
        const data = e.response?.data as { message?: string; errors?: Record<string, string[]> } | undefined;
        const first = data?.errors ? Object.values(data.errors)[0]?.[0] : undefined;
        return first ?? data?.message ?? fallback;
    }
    return fallback;
}

const POLL_MS = 2000;

interface PitchResponse {
    pitch: PitchState;
    urls: Record<number, string>;
}

/**
 * Afinación y tono de la canción. Consulta el avance cada 2 s solo mientras
 * hay un trabajo en cola o en marcha. `urls` son las de las pistas que deben
 * sonar (las transpuestas si hay un cambio de tono activo).
 */
export function usePitch(songId: number, initial: PitchState, initialUrls: Record<number, string>) {
    const [state, setState] = useState(initial);
    const [urls, setUrls] = useState(initialUrls);
    const busy = pitchBusy(state);
    const alive = useRef(true);

    useEffect(() => {
        alive.current = true;
        return () => {
            alive.current = false;
        };
    }, []);

    const take = useCallback((r: PitchResponse) => {
        if (!alive.current) return;
        setState(r.pitch);
        setUrls((prev) => (JSON.stringify(prev) === JSON.stringify(r.urls) ? prev : r.urls));
    }, []);

    useEffect(() => {
        if (!busy) return;
        const id = window.setInterval(async () => {
            try {
                const { data } = await axios.get<PitchResponse>(route('songs.pitch.show', songId));
                take(data);
            } catch {
                // se reintenta en la siguiente vuelta
            }
        }, POLL_MS);
        return () => window.clearInterval(id);
    }, [busy, songId, take]);

    const call = useCallback(
        async (fn: () => Promise<{ data: PitchResponse }>, fallback: string): Promise<string | null> => {
            try {
                take((await fn()).data);
                return null;
            } catch (e) {
                return errorMessage(e, fallback);
            }
        },
        [take],
    );

    const detect = useCallback(() => call(() => axios.post(route('songs.pitch.detect', songId)), 'No se pudo medir la afinación.'), [call, songId]);
    const apply = useCallback(
        (semitones: number, fix: boolean, stems: string[]) =>
            call(() => axios.post(route('songs.pitch.apply', songId), { semitones, fix, stems }), 'No se pudo cambiar el tono.'),
        [call, songId],
    );
    const cancel = useCallback(() => call(() => axios.post(route('songs.pitch.cancel', songId)), 'No se pudo cancelar.'), [call, songId]);

    return { state, urls, busy, detect, apply, cancel };
}
