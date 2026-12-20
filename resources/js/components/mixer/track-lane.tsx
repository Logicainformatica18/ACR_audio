import { isZone, mergedZones, type RegionKind, type Silence } from '@/lib/mixer/engine';
import { regionEdit, type RegionPart } from '@/lib/mixer/regions';
import { clamp, fmtR } from '@/lib/mixer/time';
import { cn } from '@/lib/utils';
import { useEffect, useRef, useState } from 'react';

interface Props {
    label: string;
    color: string;
    duration: number;
    envelope: Float32Array | null;
    /** Silencios y zonas activas de esta pista. */
    silences: Silence[];
    dimmed: boolean;
    /** Qué crea el arrastre: silencio o zona activa (con Shift, lo otro). */
    mode: RegionKind;
    /** Zonas activas apagadas temporalmente (la pista suena completa). */
    zonesOff: boolean;
    onSeek: (t: number) => void;
    onAddRegion: (start: number, end: number, kind: RegionKind) => void;
    onChangeRegion: (key: number, start: number, end: number) => void;
    onRemoveSilence: (key: number) => void;
    onModeChange: (mode: RegionKind) => void;
    onZonesOffChange: (off: boolean) => void;
    headRef: (el: HTMLDivElement | null) => void;
    /** % de descarga mientras el audio aún no está listo (la onda ya se ve); null = listo. */
    loading?: number | null;
    /** Capa encima de la onda (p. ej. el corte del final de la canción). */
    overlay?: React.ReactNode;
}

const pct = (t: number, d: number) => (d ? clamp(t / d, 0, 1) * 100 : 0) + '%';
const width = (a: number, b: number, d: number) => (d ? ((b - a) / d) * 100 : 0) + '%';
const HATCH = 'bg-[repeating-linear-gradient(135deg,var(--mx-hatch)_0_5px,transparent_5px_11px)]';

/**
 * Carril de una pista: onda, silencios (rayados), zonas activas (verde, con lo
 * de fuera atenuado) y cabezal. Clic = saltar; arrastrar = crear un silencio o
 * una zona según el modo (Shift: lo otro). Cada región se mueve arrastrándola,
 * se redimensiona por sus bordes y se borra con ×.
 */
export function TrackLane({
    label,
    color,
    duration,
    envelope,
    silences,
    dimmed,
    mode,
    zonesOff,
    onSeek,
    onAddRegion,
    onChangeRegion,
    onRemoveSilence,
    onModeChange,
    onZonesOffChange,
    headRef,
    loading = null,
    overlay = null,
}: Props) {
    const laneRef = useRef<HTMLDivElement>(null);
    const canvasRef = useRef<HTMLCanvasElement>(null);
    const [ghost, setGhost] = useState<{ a: number; b: number; kind: RegionKind } | null>(null);
    /** Región que se está moviendo o redimensionando (vista previa hasta soltar). */
    const [edit, setEdit] = useState<{ key: number; start: number; end: number } | null>(null);

    // Dibuja la onda (y la redibuja si cambia el tamaño).
    useEffect(() => {
        const c = canvasRef.current;
        if (!c || !envelope) return;
        const draw = () => {
            const w = c.clientWidth;
            const h = c.clientHeight;
            if (!w || !h) return;
            const dpr = window.devicePixelRatio || 1;
            c.width = Math.round(w * dpr);
            c.height = Math.round(h * dpr);
            const g = c.getContext('2d');
            if (!g) return;
            g.setTransform(dpr, 0, 0, dpr, 0, 0);
            g.clearRect(0, 0, w, h);
            g.fillStyle = color;
            const N = envelope.length;
            const mid = h / 2;
            for (let x = 0; x < w; x++) {
                const a = Math.floor((x / w) * N);
                const b = Math.max(a + 1, Math.floor(((x + 1) / w) * N));
                let m = 0;
                for (let i = a; i < b && i < N; i++) if (envelope[i] > m) m = envelope[i];
                const bh = Math.max(1, Math.min(1, m * 1.1) * h * 0.86);
                g.fillRect(x, mid - bh / 2, 1, bh);
            }
        };
        draw();
        const ro = new ResizeObserver(draw);
        ro.observe(c);
        return () => ro.disconnect();
    }, [envelope, color]);

    const onPointerDown = (e: React.PointerEvent<HTMLDivElement>) => {
        if (loading !== null || e.button !== 0 || (e.target as HTMLElement).closest('[data-region],[data-lane-control]')) return;
        const lane = laneRef.current!;
        const rect = lane.getBoundingClientRect();
        const tAt = (x: number) => clamp((x - rect.left) / rect.width, 0, 1) * duration;
        const kind: RegionKind = e.shiftKey ? (mode === 'zone' ? 'silence' : 'zone') : mode;
        const x0 = e.clientX;
        let x1 = x0;
        let dragging = false;
        lane.setPointerCapture(e.pointerId);

        const move = (ev: PointerEvent) => {
            x1 = ev.clientX;
            if (!dragging && Math.abs(x1 - x0) > 5) dragging = true;
            if (dragging) setGhost({ a: tAt(Math.min(x0, x1)), b: tAt(Math.max(x0, x1)), kind });
        };
        const up = () => {
            lane.removeEventListener('pointermove', move);
            lane.removeEventListener('pointerup', up);
            lane.removeEventListener('pointercancel', up);
            setGhost(null);
            if (dragging) {
                const a = tAt(Math.min(x0, x1));
                const b = tAt(Math.max(x0, x1));
                if (b - a >= 0.2) onAddRegion(a, b, kind);
            } else onSeek(tAt(x0));
        };
        lane.addEventListener('pointermove', move);
        lane.addEventListener('pointerup', up);
        lane.addEventListener('pointercancel', up);
    };

    /** Mover (centro) o redimensionar (bordes) una región ya creada. */
    const onRegionDown = (e: React.PointerEvent<HTMLDivElement>, r: Silence, part: RegionPart) => {
        if (loading !== null || e.button !== 0 || (e.target as HTMLElement).closest('button')) return;
        e.stopPropagation();
        const el = e.currentTarget;
        const rect = laneRef.current!.getBoundingClientRect();
        const x0 = e.clientX;
        let moved = false;
        let last = { start: r.start, end: r.end };
        el.setPointerCapture(e.pointerId);
        const move = (ev: PointerEvent) => {
            if (!moved && Math.abs(ev.clientX - x0) <= 4) return;
            moved = true;
            last = regionEdit(r, part, ((ev.clientX - x0) / rect.width) * duration, duration);
            setEdit({ key: r.key, ...last });
        };
        const up = () => {
            el.removeEventListener('pointermove', move);
            el.removeEventListener('pointerup', up);
            el.removeEventListener('pointercancel', up);
            setEdit(null);
            if (moved) onChangeRegion(r.key, last.start, last.end);
            else onSeek(clamp((x0 - rect.left) / rect.width, 0, 1) * duration);
        };
        el.addEventListener('pointermove', move);
        el.addEventListener('pointerup', up);
        el.addEventListener('pointercancel', up);
    };

    const shown = silences.map((s) => (edit?.key === s.key ? { ...s, start: edit.start, end: edit.end } : s));
    const zones = shown.filter(isZone);
    const silent = shown.filter((s) => !isZone(s));
    // Lo que queda fuera de las zonas (atenuado): la pista no suena ahí.
    const outside: { start: number; end: number }[] = [];
    if (zones.length && !zonesOff) {
        let cursor = 0;
        for (const z of mergedZones(zones, zones[0].trackId)) {
            if (z.start > cursor) outside.push({ start: cursor, end: z.start });
            cursor = Math.max(cursor, z.end);
        }
        if (duration > cursor) outside.push({ start: cursor, end: duration });
    }
    const otherKind = mode === 'zone' ? 'un silencio' : 'una zona activa';

    const region = (s: Silence) => {
        const zone = isZone(s);
        const what = zone ? 'Zona activa' : 'Silencio';
        return (
            <div
                key={s.key}
                data-region
                onPointerDown={(e) => onRegionDown(e, s, 'move')}
                className={cn(
                    'absolute inset-y-0 cursor-grab touch-none border-x-2 active:cursor-grabbing',
                    zone
                        ? cn(
                              'border-emerald-600 bg-emerald-500/15 dark:border-emerald-400 dark:bg-emerald-400/15',
                              zonesOff && 'border-dashed opacity-50',
                          )
                        : cn('border-[var(--mx-muted)]', HATCH),
                    edit?.key === s.key && 'ring-2 ring-[var(--mx-accent)]',
                )}
                style={{ left: pct(s.start, duration), width: width(s.start, s.end, duration) }}
                title={`${what} de ${label}: ${fmtR(s.start)} a ${fmtR(s.end)}${zone && zonesOff ? ' (zonas apagadas)' : ''}. Arrastra para moverla; los bordes, para cambiar su tamaño.`}
            >
                <div className="absolute inset-y-0 -left-1.5 w-3 cursor-ew-resize" onPointerDown={(e) => onRegionDown(e, s, 'start')} aria-hidden />
                <div className="absolute inset-y-0 -right-1.5 w-3 cursor-ew-resize" onPointerDown={(e) => onRegionDown(e, s, 'end')} aria-hidden />
                <button
                    type="button"
                    onClick={(e) => {
                        e.stopPropagation();
                        onRemoveSilence(s.key);
                    }}
                    className="bg-background text-foreground ring-border absolute top-1 right-1 grid size-[22px] place-items-center rounded-full text-sm leading-none ring-1"
                    aria-label={`Quitar ${what.toLowerCase()} de ${label} de ${fmtR(s.start)} a ${fmtR(s.end)}`}
                >
                    ×
                </button>
            </div>
        );
    };

    return (
        <div
            ref={laneRef}
            onPointerDown={onPointerDown}
            className="group/lane relative min-h-[60px] cursor-crosshair touch-pan-y overflow-hidden rounded-md bg-[var(--mx-lane)] select-none lg:min-h-[64px]"
            aria-label={`Pista ${label}: haz clic para saltar, arrastra para programar ${mode === 'zone' ? 'una zona activa' : 'un silencio'} (con Shift, ${otherKind})`}
        >
            <canvas ref={canvasRef} className={'absolute inset-0 size-full transition-opacity ' + (dimmed || loading !== null ? 'opacity-25' : '')} />
            {outside.map((o, i) => (
                <div
                    key={`o${i}`}
                    className="pointer-events-none absolute inset-y-0 bg-[var(--mx-lane)]/70"
                    style={{ left: pct(o.start, duration), width: width(o.start, o.end, duration) }}
                    aria-hidden
                />
            ))}
            {loading !== null && (
                <div className="text-muted-foreground absolute inset-0 grid cursor-wait place-items-center text-sm">
                    <span className="bg-background/80 rounded px-2 py-0.5">Cargando audio… {loading}%</span>
                </div>
            )}
            {zones.map(region)}
            {silent.map(region)}
            {ghost && (
                <div
                    className={cn(
                        'pointer-events-none absolute inset-y-0 border-x-2 border-dashed',
                        ghost.kind === 'zone'
                            ? 'border-emerald-600 bg-emerald-500/20 dark:border-emerald-400'
                            : cn('border-[var(--mx-accent)]', HATCH),
                    )}
                    style={{ left: pct(ghost.a, duration), width: width(ghost.a, ghost.b, duration) }}
                />
            )}
            {overlay}
            <div ref={headRef} className="pointer-events-none absolute inset-y-0 left-0 -ml-px w-0.5 bg-[var(--mx-accent)]" />
            {/* Modo de la pista y, si tiene zonas, el interruptor para apagarlas sin borrarlas. */}
            <div
                data-lane-control
                className="absolute bottom-1 left-1 flex gap-1 text-[11px] leading-none"
                onPointerDown={(e) => e.stopPropagation()}
            >
                <button
                    type="button"
                    onClick={() => onModeChange(mode === 'zone' ? 'silence' : 'zone')}
                    className={cn(
                        'bg-background/85 rounded-full border px-2 py-1 font-medium opacity-70 shadow-sm transition-opacity group-hover/lane:opacity-100 focus-visible:opacity-100',
                        mode === 'zone' && 'border-emerald-600 text-emerald-800 opacity-100 dark:border-emerald-400 dark:text-emerald-300',
                    )}
                    title={`Arrastrar crea ${mode === 'zone' ? 'una zona activa (la pista solo suena en sus zonas)' : 'un silencio'}. Con Shift, ${otherKind}. Clic para cambiar.`}
                    aria-label={`Modo de ${label}: ${mode === 'zone' ? 'zonas activas' : 'silencios'}. Cambiar`}
                >
                    {mode === 'zone' ? 'Zonas activas' : 'Silencios'}
                </button>
                {zones.length > 0 && (
                    <button
                        type="button"
                        aria-pressed={!zonesOff}
                        onClick={() => onZonesOffChange(!zonesOff)}
                        className={cn(
                            'bg-background/85 rounded-full border px-2 py-1 font-medium shadow-sm',
                            zonesOff
                                ? 'text-muted-foreground line-through'
                                : 'border-emerald-600 text-emerald-800 dark:border-emerald-400 dark:text-emerald-300',
                        )}
                        title={
                            zonesOff
                                ? 'Zonas apagadas: la pista suena completa. Clic para volver a usarlas.'
                                : 'Apagar las zonas sin borrarlas (la pista suena completa)'
                        }
                    >
                        Zonas {zonesOff ? 'apagadas' : 'encendidas'}
                    </button>
                )}
            </div>
        </div>
    );
}
