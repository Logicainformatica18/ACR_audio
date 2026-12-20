import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Switch } from '@/components/ui/switch';
import { formatCents, formatHz, formatSemitones, halfStepDownHint, pitchBusy, transposeKey, type PitchState } from '@/lib/mixer/pitch';
import { cn } from '@/lib/utils';
import { AlertTriangle, Ban, CheckCircle2, Download, LoaderCircle, Minus, Music2, Plus, RotateCcw, Search } from 'lucide-react';
import { useEffect, useState } from 'react';

/** Botón de la barra: "Tono" o "Tono +2 · 440" si hay un cambio activo. */
export function PitchButton({ state, onClick }: { state: PitchState; onClick: () => void }) {
    const busy = pitchBusy(state);
    const active = state.version !== null;
    return (
        <Button
            variant={active ? 'secondary' : 'ghost'}
            size="sm"
            onClick={onClick}
            title="Afinación (A4 = 440 Hz) y cambio de tono de todas las pistas"
        >
            {busy ? <LoaderCircle className="animate-spin" /> : <Music2 />}
            Tono
            {active && (
                <span className="font-semibold tabular-nums">
                    {formatSemitones(state.active_semitones)}
                    {state.active_fix ? ' · 440' : ''}
                </span>
            )}
            {busy && state.progress !== null && <span className="tabular-nums">{state.progress}%</span>}
        </Button>
    );
}

interface PanelProps {
    songId: number;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    state: PitchState;
    /** Nombre visible de cada pista ("vocals" -> "Voz"). */
    stemLabels: Record<string, string>;
    /** Tonalidad detectada por el motor de acordes (sin transponer). */
    originalKey: string | null;
    chords: { start: number; end: number; chord: string }[];
    /** Se están descargando las pistas con el tono nuevo. */
    swapping: number | null;
    onApply: (semitones: number, fix: boolean, stems: string[]) => void;
    onDetect: () => void;
    onCancel: () => void;
}

export function PitchPanel({
    songId,
    open,
    onOpenChange,
    state,
    stemLabels,
    originalKey,
    chords,
    swapping,
    onApply,
    onDetect,
    onCancel,
}: PanelProps) {
    const busy = pitchBusy(state);
    const [semitones, setSemitones] = useState(state.semitones);
    const [fix, setFix] = useState(state.fix);
    const [stems, setStems] = useState<string[]>(state.stems);

    // Al abrir, el borrador parte de lo último que se pidió.
    useEffect(() => {
        if (!open) return;
        setSemitones(state.semitones);
        setFix(state.fix);
        setStems(state.stems);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const max = state.max_semitones;
    const tuning = state.tuning;
    const newKey = transposeKey(originalKey, semitones);
    const hint = halfStepDownHint(originalKey, chords, tuning);
    const unchanged = semitones === state.active_semitones && fix === state.active_fix && sameSet(stems, state.stems) && state.version !== null;
    const isOriginal = semitones === 0 && !fix;
    const toggleStem = (stem: string, on: boolean) => setStems((prev) => (on ? [...new Set([...prev, stem])] : prev.filter((s) => s !== stem)));

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent side="right" className="w-full gap-3 overflow-y-auto sm:max-w-md">
                <SheetHeader className="pb-0">
                    <SheetTitle>Afinación y tono</SheetTitle>
                    <SheetDescription>
                        Cambia la tonalidad de todas las pistas sin cambiar el tempo y corrige la afinación a A4 = 440 Hz, en un solo paso.
                    </SheetDescription>
                </SheetHeader>

                <div className="space-y-4 px-4 pb-4 text-sm">
                    {/* Lo detectado */}
                    <section className="bg-muted/40 space-y-1 rounded-lg border p-3">
                        <p>
                            Tonalidad original: <strong>{originalKey ?? 'sin detectar (detecta los acordes)'}</strong>
                        </p>
                        {tuning ? (
                            <p>
                                Referencia detectada:{' '}
                                <strong>
                                    {formatHz(tuning.hz)}, {formatCents(tuning.cents)}
                                </strong>{' '}
                                {tuning.in_tune ? (
                                    <span className="text-emerald-700 dark:text-emerald-400">· en 440 (±{state.in_tune_cents} cents)</span>
                                ) : null}
                                {tuning.confidence !== null && (
                                    <span className="text-muted-foreground"> · confianza {Math.round(tuning.confidence * 100)} %</span>
                                )}
                            </p>
                        ) : (
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="text-muted-foreground">Afinación sin medir.</span>
                                <Button variant="outline" size="sm" className="h-7" disabled={busy} onClick={onDetect}>
                                    <Search /> Detectar afinación
                                </Button>
                            </div>
                        )}
                        {state.version !== null && (
                            <p>
                                Sonando ahora: <strong>{formatSemitones(state.active_semitones)} semitonos</strong>
                                {state.active_fix ? ' corregido a 440' : ''}
                                {originalKey && <> · {transposeKey(originalKey, state.active_semitones)}</>}
                                {state.verify_cents !== null && (
                                    <span
                                        className={cn(
                                            'block text-xs',
                                            Math.abs(state.verify_cents) <= 3
                                                ? 'text-emerald-700 dark:text-emerald-400'
                                                : 'text-amber-700 dark:text-amber-400',
                                        )}
                                    >
                                        Verificación tras corregir: {formatCents(state.verify_cents)}
                                    </span>
                                )}
                            </p>
                        )}
                    </section>

                    {hint && (
                        <div className="flex gap-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
                            <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                            <div className="space-y-1">
                                <p>
                                    <strong>Posible afinación medio tono abajo (Eb).</strong> La afinación solo ve ±50 cents: una canción tocada medio
                                    tono abajo aparece «en 440» pero en otra tonalidad.
                                </p>
                                <Button variant="outline" size="sm" className="h-7" disabled={busy} onClick={() => setSemitones(1)}>
                                    Subir +1 semitono (afinación estándar)
                                </Button>
                            </div>
                        </div>
                    )}

                    {/* Semitonos */}
                    <section className="space-y-2">
                        <p className="font-medium">Semitonos</p>
                        <div className="flex items-center gap-2">
                            <Button
                                variant="outline"
                                size="icon"
                                disabled={busy || semitones <= -max}
                                onClick={() => setSemitones((s) => s - 1)}
                                aria-label="Bajar un semitono"
                            >
                                <Minus />
                            </Button>
                            <input
                                type="range"
                                min={-max}
                                max={max}
                                step={1}
                                value={semitones}
                                disabled={busy}
                                onChange={(e) => setSemitones(Number(e.target.value))}
                                className="flex-1 accent-[var(--mx-accent)]"
                                aria-label="Semitonos"
                            />
                            <Button
                                variant="outline"
                                size="icon"
                                disabled={busy || semitones >= max}
                                onClick={() => setSemitones((s) => s + 1)}
                                aria-label="Subir un semitono"
                            >
                                <Plus />
                            </Button>
                            <span className="w-10 text-right text-lg font-semibold tabular-nums">{formatSemitones(semitones)}</span>
                        </div>
                        {originalKey && semitones !== 0 && (
                            <p>
                                Tonalidad nueva: <strong>{newKey}</strong>
                            </p>
                        )}
                        {Math.abs(semitones) > state.warn_semitones && (
                            <p className="text-amber-700 dark:text-amber-400">
                                Más de ±{state.warn_semitones} semitonos la calidad baja notablemente, sobre todo en la voz.
                            </p>
                        )}
                    </section>

                    {/* Corrección */}
                    <label className="flex items-center justify-between gap-3">
                        <span>
                            <span className="font-medium">Corregir a 440</span>
                            <span className="text-muted-foreground block text-xs">
                                {tuning
                                    ? tuning.in_tune
                                        ? `Ya está en 440 (${formatCents(tuning.cents)}); se ajusta igual.`
                                        : `Se ajusta ${formatCents(-tuning.cents)} junto con los semitonos.`
                                    : 'Se mide la afinación antes de transponer.'}
                            </span>
                        </span>
                        <Switch checked={fix} onCheckedChange={setFix} disabled={busy} />
                    </label>

                    {/* Pistas */}
                    <section className="space-y-1.5">
                        <p className="font-medium">Pistas que cambian de tono</p>
                        <div className="grid grid-cols-2 gap-1.5">
                            {state.available_stems.map((stem) => (
                                <label key={stem} className="flex items-center gap-2">
                                    <Checkbox checked={stems.includes(stem)} disabled={busy} onCheckedChange={(v) => toggleStem(stem, v === true)} />
                                    {stemLabels[stem] ?? stem}
                                </label>
                            ))}
                        </div>
                        <p className="text-muted-foreground text-xs">
                            La batería no se transpone por defecto: suena artificial. Las demás quedan sincronizadas.
                        </p>
                    </section>

                    {!state.rubberband && (
                        <p className="text-amber-700 dark:text-amber-400">
                            No se encuentra rubberband: se usa el respaldo de librosa (peor calidad). Ejecuta instalar.bat.
                        </p>
                    )}

                    {/* Estado y acciones */}
                    {busy ? (
                        <div className="space-y-2" role="status">
                            <p className="flex items-center gap-2">
                                <LoaderCircle className="size-4 animate-spin" />
                                {state.status === 'pending'
                                    ? 'En cola… (¿está abierta la ventana «ACORDES» de iniciar.bat?)'
                                    : state.action === 'detect'
                                      ? `Midiendo la afinación… ${state.progress ?? 0}%`
                                      : `Cambiando el tono… ${state.progress ?? 0}%`}
                            </p>
                            <div className="bg-muted h-2 overflow-hidden rounded-full">
                                <div className="h-full bg-[var(--mx-accent)] transition-[width]" style={{ width: `${state.progress ?? 0}%` }} />
                            </div>
                            <Button variant="outline" size="sm" onClick={onCancel}>
                                <Ban /> Cancelar
                            </Button>
                        </div>
                    ) : (
                        <div className="flex flex-wrap gap-2">
                            <Button disabled={unchanged || (!isOriginal && stems.length === 0)} onClick={() => onApply(semitones, fix, stems)}>
                                {isOriginal ? <RotateCcw /> : <CheckCircle2 />}
                                {isOriginal ? 'Volver al tono original' : 'Aplicar'}
                            </Button>
                            {state.version !== null && (
                                <Button variant="outline" asChild>
                                    <a href={route('songs.pitch.download', songId)} download>
                                        <Download /> Descargar WAV
                                    </a>
                                </Button>
                            )}
                        </div>
                    )}
                    {swapping !== null && (
                        <p className="text-muted-foreground flex items-center gap-2" role="status">
                            <LoaderCircle className="size-4 animate-spin" /> Cargando las pistas con el tono nuevo… {swapping}%
                        </p>
                    )}
                    {state.status === 'failed' && state.error && (
                        <p className="text-red-700 dark:text-red-400" role="alert">
                            Error: {state.error}
                        </p>
                    )}
                    <p className="text-muted-foreground text-xs">
                        Los acordes y la tonalidad se muestran transpuestos sin volver a analizar. «Descargar WAV» baja un ZIP con la mezcla y cada
                        pista (por ejemplo «cancion_+2st_440.wav»). Silencios, zonas, corte del final y exportación siguen funcionando igual.
                    </p>
                </div>
            </SheetContent>
        </Sheet>
    );
}

function sameSet(a: string[], b: string[]): boolean {
    return a.length === b.length && a.every((x) => b.includes(x));
}
