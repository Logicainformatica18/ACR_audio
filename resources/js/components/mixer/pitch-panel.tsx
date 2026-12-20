import { Button } from '@/components/ui/button';
import { formatCents, formatHz, formatSemitones, halfStepDownHint, transposeKey, tuningBusy, type TuningState } from '@/lib/mixer/pitch';
import { clampCents, clampSemitones, MAX_CENTS, MAX_SEMITONES, WARN_SEMITONES } from '@/lib/mixer/pitch-shift';
import { AlertTriangle, Ban, LoaderCircle, Minus, Music2, Plus, RotateCcw, Search, Target, X } from 'lucide-react';

export interface Pitch {
    semitones: number;
    cents: number;
}

/** Botón de la barra: "Tono" o "Tono +2 · −12 c" si hay un cambio. */
export function PitchButton({ pitch, open, onClick }: { pitch: Pitch; open: boolean; onClick: () => void }) {
    const active = pitch.semitones !== 0 || pitch.cents !== 0;
    return (
        <Button
            variant={active ? 'secondary' : 'ghost'}
            size="sm"
            onClick={onClick}
            aria-expanded={open}
            title="Cambiar el tono de la canción (sin cambiar la velocidad) y corregir la afinación a 440"
        >
            <Music2 /> Tono
            {active && (
                <span className="font-semibold tabular-nums">
                    {formatSemitones(pitch.semitones)}
                    {pitch.cents !== 0 && ` · ${pitch.cents > 0 ? '+' : '−'}${Math.abs(pitch.cents)} c`}
                </span>
            )}
        </Button>
    );
}

interface PanelProps {
    pitch: Pitch;
    onChange: (next: Pitch) => void;
    tuning: TuningState;
    /** Tonalidad detectada por el motor de acordes (en el tono original). */
    originalKey: string | null;
    chords: { start: number; end: number; chord: string }[];
    /** Se está midiendo para corregir apenas termine. */
    fixPending: boolean;
    onFix: () => void;
    onDetect: () => void;
    onCancel: () => void;
    onClose: () => void;
    /** El navegador no permite el efecto (sin https ni localhost). */
    error: string | null;
}

/**
 * Controles del tono, en la página (no en una ventana) para poder moverlos
 * mientras suena: semitonos, ajuste fino en cents, «Corregir a 440» y «Reset».
 */
export function PitchPanel({ pitch, onChange, tuning, originalKey, chords, fixPending, onFix, onDetect, onCancel, onClose, error }: PanelProps) {
    const busy = tuningBusy(tuning);
    const detected = tuning.detected;
    const hint = halfStepDownHint(originalKey, chords, detected);
    const setSemitones = (n: number) => onChange({ ...pitch, semitones: clampSemitones(n) });
    const setCents = (n: number) => onChange({ ...pitch, cents: clampCents(n) });
    const isOriginal = pitch.semitones === 0 && pitch.cents === 0;

    return (
        <section aria-label="Tono" className="bg-card space-y-3 rounded-lg border border-l-[5px] border-l-[var(--mx-accent)] p-3 text-sm">
            <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                <h2 className="text-base font-semibold">Tono</h2>
                <span>
                    Tonalidad: <strong>{originalKey ?? 'sin detectar'}</strong>
                    {originalKey && pitch.semitones !== 0 && (
                        <>
                            {' '}
                            → <strong>{transposeKey(originalKey, pitch.semitones)}</strong>
                        </>
                    )}
                </span>
                <span>
                    Referencia:{' '}
                    {detected ? (
                        <>
                            <strong>
                                {formatHz(detected.hz)}, {formatCents(detected.cents)}
                            </strong>
                            {detected.in_tune && <span className="text-emerald-700 dark:text-emerald-400"> · en 440</span>}
                            {detected.confidence !== null && (
                                <span className="text-muted-foreground"> · confianza {Math.round(detected.confidence * 100)} %</span>
                            )}
                        </>
                    ) : (
                        <span className="text-muted-foreground">sin medir</span>
                    )}
                </span>
                <Button variant="ghost" size="icon" className="ml-auto size-7" onClick={onClose} aria-label="Cerrar el panel de tono">
                    <X />
                </Button>
            </div>

            {hint && (
                <div className="flex flex-wrap items-center gap-2 rounded-md border border-amber-300 bg-amber-50 px-2.5 py-1.5 text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
                    <AlertTriangle className="size-4 shrink-0" />
                    <span className="min-w-0 flex-1">
                        <strong>Posible afinación medio tono abajo (Eb).</strong> La afinación solo ve ±50 cents: tocada medio tono abajo aparece «en
                        440» pero en otra tonalidad.
                    </span>
                    <Button variant="outline" size="sm" className="h-7" onClick={() => setSemitones(1)}>
                        +1 semitono
                    </Button>
                </div>
            )}

            <div className="grid gap-3 md:grid-cols-2">
                <div className="space-y-1">
                    <div className="flex items-center justify-between">
                        <label htmlFor="pitch-semitones" className="font-medium">
                            Semitonos
                        </label>
                        <span className="text-lg font-semibold tabular-nums">{formatSemitones(pitch.semitones)}</span>
                    </div>
                    <div className="flex items-center gap-2">
                        <Button
                            variant="outline"
                            size="icon"
                            className="size-8"
                            disabled={pitch.semitones <= -MAX_SEMITONES}
                            onClick={() => setSemitones(pitch.semitones - 1)}
                            aria-label="Bajar un semitono"
                        >
                            <Minus />
                        </Button>
                        <input
                            id="pitch-semitones"
                            type="range"
                            min={-MAX_SEMITONES}
                            max={MAX_SEMITONES}
                            step={1}
                            value={pitch.semitones}
                            onChange={(e) => setSemitones(Number(e.target.value))}
                            onKeyDown={(e) => e.stopPropagation()}
                            className="flex-1 accent-[var(--mx-accent)]"
                        />
                        <Button
                            variant="outline"
                            size="icon"
                            className="size-8"
                            disabled={pitch.semitones >= MAX_SEMITONES}
                            onClick={() => setSemitones(pitch.semitones + 1)}
                            aria-label="Subir un semitono"
                        >
                            <Plus />
                        </Button>
                    </div>
                    {Math.abs(pitch.semitones) > WARN_SEMITONES && (
                        <p className="text-amber-700 dark:text-amber-400">
                            Más de ±{WARN_SEMITONES} semitonos la calidad baja, sobre todo en la voz.
                        </p>
                    )}
                </div>

                <div className="space-y-1">
                    <div className="flex items-center justify-between">
                        <label htmlFor="pitch-cents" className="font-medium">
                            Ajuste fino
                        </label>
                        <span className="text-lg font-semibold tabular-nums">{pitch.cents === 0 ? '0' : formatCents(pitch.cents)}</span>
                    </div>
                    <input
                        id="pitch-cents"
                        type="range"
                        min={-MAX_CENTS}
                        max={MAX_CENTS}
                        step={1}
                        value={pitch.cents}
                        onChange={(e) => setCents(Number(e.target.value))}
                        onKeyDown={(e) => e.stopPropagation()}
                        className="h-8 w-full accent-[var(--mx-accent)]"
                    />
                </div>
            </div>

            <div className="flex flex-wrap items-center gap-2">
                <Button
                    variant="outline"
                    size="sm"
                    onClick={onFix}
                    disabled={fixPending}
                    title="Ajusta los cents para que la canción quede en A4 = 440 Hz"
                >
                    {fixPending ? <LoaderCircle className="animate-spin" /> : <Target />} Corregir a 440
                </Button>
                <Button variant="outline" size="sm" onClick={() => onChange({ semitones: 0, cents: 0 })} disabled={isOriginal}>
                    <RotateCcw /> Reset
                </Button>
                {busy ? (
                    <>
                        <span className="text-muted-foreground flex items-center gap-1.5" role="status">
                            <LoaderCircle className="size-3.5 animate-spin" />
                            {tuning.status === 'pending'
                                ? 'Midiendo la afinación: en cola… (¿está abierta la ventana «ACORDES»?)'
                                : `Midiendo la afinación… ${tuning.progress ?? 0}%`}
                        </span>
                        <Button variant="ghost" size="sm" onClick={onCancel}>
                            <Ban /> Cancelar
                        </Button>
                    </>
                ) : (
                    <Button variant="ghost" size="sm" onClick={onDetect} title="Volver a medir la afinación de referencia">
                        <Search /> {detected ? 'Volver a medir' : 'Medir afinación'}
                    </Button>
                )}
            </div>

            {tuning.status === 'failed' && tuning.error && (
                <p className="text-red-700 dark:text-red-400" role="alert">
                    No se pudo medir la afinación: {tuning.error}
                </p>
            )}
            {error && (
                <p className="text-red-700 dark:text-red-400" role="alert">
                    {error}
                </p>
            )}
            <p className="text-muted-foreground text-xs">
                Se aplica al instante sobre la canción completa, sin cambiar la velocidad. Los acordes se muestran en el tono nuevo. No se guarda: al
                volver a abrir la canción suena en su tono original. «Exportar mezcla» incluye el cambio de tono.
            </p>
        </section>
    );
}
