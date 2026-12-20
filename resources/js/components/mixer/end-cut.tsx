import { Button } from '@/components/ui/button';
import { type EndCut } from '@/lib/mixer/engine';
import { clamp, fmtR } from '@/lib/mixer/time';
import { Scissors, X } from 'lucide-react';
import { useState, type PointerEvent as ReactPointerEvent } from 'react';

/** Corte del final tal como se guarda: at = null, la canción suena completa. */
export interface SongEnd {
    at: number | null;
    fade: number;
}

export const END_FADES = [0, 1, 2, 3, 4, 6, 8, 10, 15, 20];
/** Lo mínimo que se puede dejar de canción (s). */
export const MIN_END = 1;

/** El corte que usa el motor (null = sin corte o fuera de la canción). */
export function activeCut(end: SongEnd, duration: number): EndCut | null {
    if (end.at === null || end.at < MIN_END) return null;
    if (duration > 0 && end.at >= duration - 0.05) return null; // cortar en el final = no cortar
    return { at: end.at, fade: end.fade };
}

const pct = (t: number, d: number) => (d ? clamp(t / d, 0, 1) * 100 : 0) + '%';

interface ControlsProps {
    end: SongEnd;
    duration: number;
    disabled: boolean;
    /** Posición del cabezal (s). */
    now: () => number;
    onChange: (end: SongEnd) => void;
}

/**
 * «Cortar el final aquí»: toda la canción (todas las pistas a la vez) termina
 * en el cabezal, bajando el volumen los últimos segundos. Con corte: dónde
 * termina, el fundido, moverlo al cabezal y quitarlo.
 */
export function EndCutControls({ end, duration, disabled, now, onChange }: ControlsProps) {
    const [hint, setHint] = useState('');
    const cut = activeCut(end, duration);

    const cutHere = () => {
        const t = now();
        if (t < MIN_END || t >= duration - 0.5) {
            setHint('Lleva el cabezal a donde quieres que termine y vuelve a pulsar.');
            return;
        }
        setHint('');
        onChange({ at: +t.toFixed(3), fade: end.fade });
    };

    if (!cut) {
        return (
            <div className="flex min-w-0 items-center gap-1">
                <Button
                    size="sm"
                    variant="ghost"
                    className="h-7 px-2 text-xs"
                    disabled={disabled}
                    onClick={cutHere}
                    title="La canción entera (todas las pistas) termina donde está el cabezal, bajando el volumen al final"
                >
                    <Scissors /> Cortar el final aquí
                </Button>
                {hint && (
                    <span className="text-muted-foreground truncate text-[11px]" role="status" title={hint}>
                        {hint}
                    </span>
                )}
            </div>
        );
    }

    return (
        <div className="flex min-w-0 items-center gap-1 text-xs" role="group" aria-label="Corte del final de la canción">
            <button
                type="button"
                disabled={disabled}
                onClick={cutHere}
                className="flex items-center gap-1 rounded px-1.5 py-1 font-medium text-amber-800 hover:bg-amber-500/10 dark:text-amber-300"
                title="Termina aquí (todas las pistas). Clic: mover el corte al cabezal. También puedes arrastrar la marca ✂ de la regla."
            >
                <Scissors className="size-3.5" /> {fmtR(cut.at)}
            </button>
            <label className="text-muted-foreground flex items-center gap-1" title="Segundos en que baja el volumen antes del corte">
                <span className="sr-only">Fundido de salida</span>
                <select
                    value={end.fade}
                    disabled={disabled}
                    onChange={(e) => onChange({ at: end.at, fade: +e.target.value })}
                    className="bg-background text-foreground rounded border px-1 py-0.5"
                    aria-label="Fundido de salida"
                >
                    {END_FADES.map((f) => (
                        <option key={f} value={f}>
                            {f === 0 ? 'seco' : `${f} s`}
                        </option>
                    ))}
                </select>
            </label>
            <Button
                size="icon"
                variant="ghost"
                className="size-6"
                disabled={disabled}
                onClick={() => onChange({ at: null, fade: end.fade })}
                aria-label="Quitar el corte del final"
                title="Quitar el corte: la canción vuelve a sonar completa"
            >
                <X />
            </Button>
        </div>
    );
}

/** Marca ✂ en la regla: se arrastra para mover el corte; sombrea lo que ya no suena. */
export function EndCutMarker({ cut, duration, onMove }: { cut: EndCut; duration: number; onMove: (at: number) => void }) {
    const [drag, setDrag] = useState<number | null>(null);
    const at = drag ?? cut.at;

    const down = (e: ReactPointerEvent<HTMLDivElement>) => {
        if (e.button !== 0) return;
        e.stopPropagation(); // no saltar a ese punto
        const ruler = e.currentTarget.parentElement!.getBoundingClientRect();
        const el = e.currentTarget;
        el.setPointerCapture(e.pointerId);
        let last = cut.at;
        const move = (ev: PointerEvent) => {
            last = clamp(((ev.clientX - ruler.left) / ruler.width) * duration, MIN_END, Math.max(MIN_END, duration - 0.1));
            setDrag(last);
        };
        const up = () => {
            el.removeEventListener('pointermove', move);
            el.removeEventListener('pointerup', up);
            el.removeEventListener('pointercancel', up);
            setDrag(null);
            if (Math.abs(last - cut.at) > 0.01) onMove(+last.toFixed(3));
        };
        el.addEventListener('pointermove', move);
        el.addEventListener('pointerup', up);
        el.addEventListener('pointercancel', up);
    };

    return (
        <>
            <EndCutShade cut={{ at, fade: cut.fade }} duration={duration} />
            <div
                onPointerDown={down}
                className="absolute inset-y-0 z-10 -ml-2 flex w-4 cursor-ew-resize touch-none justify-center"
                style={{ left: pct(at, duration) }}
                title={`Termina en ${fmtR(at)}. Arrastra para mover el corte.`}
            >
                <div className="h-full w-0.5 bg-amber-500" />
                <Scissors className="absolute top-0.5 size-3.5 rounded-sm bg-amber-500 p-px text-white" aria-hidden />
            </div>
        </>
    );
}

/**
 * Sombra del corte sobre un carril: el fundido se oscurece poco a poco y lo
 * que queda después del corte, del todo (no suena).
 */
export function EndCutShade({ cut, duration }: { cut: EndCut | null; duration: number }) {
    if (!cut || !duration) return null;
    const fadeStart = Math.max(0, cut.at - cut.fade);
    const shade = 'color-mix(in srgb, var(--mx-lane) 80%, transparent)';
    return (
        <>
            {cut.fade > 0 && (
                <div
                    className="pointer-events-none absolute inset-y-0"
                    style={{
                        left: pct(fadeStart, duration),
                        width: pct(cut.at - fadeStart, duration),
                        backgroundImage: `linear-gradient(to right, transparent, ${shade})`,
                    }}
                    aria-hidden
                />
            )}
            <div
                className="pointer-events-none absolute inset-y-0 right-0 border-l-2 border-amber-500 bg-[repeating-linear-gradient(135deg,var(--mx-hatch)_0_3px,transparent_3px_9px)]"
                style={{ left: pct(cut.at, duration), backgroundColor: shade }}
                aria-hidden
            />
        </>
    );
}
