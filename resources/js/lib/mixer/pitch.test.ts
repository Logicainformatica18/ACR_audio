import { describe, expect, it } from 'vitest';
import { formatCents, formatSemitones, halfStepDownHint, transposeChord, transposeKey, transposeNote, type Tuning } from './pitch';

const inTune: Tuning = { cents: 1, hz: 440.3, confidence: 0.9, in_tune: true };
const span = (chord: string, start: number, end: number) => ({ chord, start, end });

describe('transponer acordes y tonalidades', () => {
    it('B5-A5-G5 con +2 pasa a C#5-B5-A5', () => {
        expect(['B5', 'A5', 'G5'].map((c) => transposeChord(c, 2))).toEqual(['C#5', 'B5', 'A5']);
    });

    it('conserva la calidad, el bajo y lo que no es un acorde', () => {
        expect(transposeChord('F#m7/C#', -1)).toBe('Fm7/C');
        expect(transposeChord('Bbmaj7', 1)).toBe('Bmaj7');
        expect(transposeChord('Dm(maj7)', 12)).toBe('Dm(maj7)');
        expect(transposeChord('N', 3)).toBe('N');
        expect(transposeChord('algo', 3)).toBe('algo');
    });

    it('notas con enarmónicos y vueltas completas', () => {
        expect(transposeNote('A#', 1)).toBe('B');
        expect(transposeNote('C', -1)).toBe('B');
        expect(transposeNote('E', -12)).toBe('E');
    });

    it('tonalidades', () => {
        expect(transposeKey('B menor', 2)).toBe('C# menor');
        expect(transposeKey('Eb mayor', 1)).toBe('E mayor');
        expect(transposeKey('A menor', 0)).toBe('A menor');
        expect(transposeKey(null, 2)).toBeNull();
    });
});

describe('aviso de afinación medio tono abajo', () => {
    it('Eb menor con acordes en bemol: sí', () => {
        const chords = [span('Eb5', 0, 10), span('Ab5', 10, 15), span('Bb5', 15, 20), span('Gb', 20, 22)];
        expect(halfStepDownHint('Eb menor', chords, inTune)).toBe(true);
    });

    it('E menor: no', () => {
        expect(halfStepDownHint('E menor', [span('E5', 0, 10), span('A5', 10, 20)], inTune)).toBe(false);
    });

    it('si la afinación está muy desviada, no se sugiere', () => {
        expect(halfStepDownHint('Eb menor', [], { ...inTune, cents: 30, in_tune: false })).toBe(false);
    });

    it('sin acordes, decide la tonalidad', () => {
        expect(halfStepDownHint('Ab mayor', [], null)).toBe(true);
        expect(halfStepDownHint('C mayor', [], null)).toBe(false);
    });
});

describe('formatos', () => {
    it('cents y semitonos con signo', () => {
        expect(formatCents(12.04)).toBe('+12 cents');
        expect(formatCents(-3.46)).toBe('−3,5 cents');
        expect(formatSemitones(2)).toBe('+2');
        expect(formatSemitones(-3)).toBe('−3');
        expect(formatSemitones(0)).toBe('0');
    });
});
