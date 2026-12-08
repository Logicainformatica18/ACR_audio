import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Switch } from '@/components/ui/switch';
import { formatDuration } from '@/lib/format';
import { CROSSFADE_MAX, type ContinuousSettings, type PlaylistItem, type RepeatMode } from '@/lib/mixer/continuous';
import { type Preload } from '@/lib/mixer/use-continuous';
import { cn } from '@/lib/utils';
import { ListMusic, LoaderCircle, Repeat, Repeat1, Settings2, Shuffle, Volume2 } from 'lucide-react';
import { useEffect, useRef } from 'react';

/** «1 de 11»: posición de la canción en el orden de reproducción. */
export function positionLabel(order: number[], currentId: number): string {
    const i = order.indexOf(currentId);
    return `${i < 0 ? 1 : i + 1} de ${order.length}`;
}

const crossfadeText = (s: number) => (s === 0 ? 'corte directo' : `${String(s).replace('.', ',')} s`);

interface ControlsProps {
    playlist: PlaylistItem[];
    order: number[];
    currentId: number;
    nextId: number | null;
    settings: ContinuousSettings;
    onChange: (patch: Partial<ContinuousSettings>) => void;
    onOpenList: () => void;
}

/**
 * Reproducción continua en la barra de transporte, en una sola línea:
 * «Ahora · Siguiente», el interruptor, «Lista (1 de 11)» y ⚙ con crossfade,
 * aleatorio, repetir y mantener la mezcla.
 */
export function ContinuousControls({ playlist, order, currentId, nextId, settings, onChange, onOpenList }: ControlsProps) {
    if (playlist.length < 2) return null; // sola en su carpeta: no hay a qué pasar
    const title = (id: number | null) => (id === null ? null : (playlist.find((p) => p.id === id)?.title ?? null));
    const now = title(currentId);
    const next = title(nextId);

    return (
        <div className="flex min-w-0 flex-1 basis-[28rem] items-center gap-2">
            <p className="text-muted-foreground min-w-0 flex-1 truncate text-sm" title={`Ahora: ${now ?? ''}${next ? ` · Siguiente: ${next}` : ''}`}>
                <span className="text-foreground font-medium">Ahora:</span> {now}
                {next && (
                    <>
                        {' · '}
                        <span className="text-foreground font-medium">Siguiente:</span> {next}
                    </>
                )}
            </p>
            <label className="flex shrink-0 items-center gap-1.5 text-sm" title="Al terminar una canción, empieza sola la siguiente">
                <Switch checked={settings.enabled} onCheckedChange={(v) => onChange({ enabled: v })} aria-label="Reproducción continua" />
                <span className="hidden xl:inline">Continua</span>
            </label>
            <Button size="sm" variant="outline" className="shrink-0" onClick={onOpenList} title="Ver la lista de reproducción">
                <ListMusic /> Lista ({positionLabel(order, currentId)})
            </Button>
            <ContinuousSettingsMenu settings={settings} onChange={onChange} />
        </div>
    );
}

const REPEAT_LABEL: Record<RepeatMode, string> = { off: 'No repetir', all: 'Repetir la lista', one: 'Repetir esta canción' };

function ContinuousSettingsMenu({ settings, onChange }: { settings: ContinuousSettings; onChange: (patch: Partial<ContinuousSettings>) => void }) {
    const RepeatIcon = settings.repeat === 'one' ? Repeat1 : Repeat;
    return (
        <DropdownMenu modal={false}>
            <DropdownMenuTrigger asChild>
                <Button
                    size="icon"
                    variant="ghost"
                    className="shrink-0"
                    aria-label="Ajustes de la reproducción continua"
                    title="Crossfade, aleatorio, repetir"
                >
                    <Settings2 />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-72">
                <DropdownMenuLabel>Reproducción continua</DropdownMenuLabel>
                {/* El deslizador no es un elemento del menú: sus teclas no deben moverse por el menú. */}
                <div className="px-2 py-1.5" onKeyDown={(e) => e.stopPropagation()}>
                    <label className="flex items-center justify-between text-sm" htmlFor="mx-crossfade">
                        Crossfade <span className="text-muted-foreground tabular-nums">{crossfadeText(settings.crossfade)}</span>
                    </label>
                    <input
                        id="mx-crossfade"
                        type="range"
                        min={0}
                        max={CROSSFADE_MAX}
                        step={0.5}
                        value={settings.crossfade}
                        onChange={(e) => onChange({ crossfade: +e.target.value })}
                        className="w-full accent-[var(--mx-accent)]"
                        aria-valuetext={crossfadeText(settings.crossfade)}
                        title="Segundos en que suenan las dos: la que termina baja y la siguiente sube"
                    />
                </div>
                <DropdownMenuSeparator />
                <DropdownMenuCheckboxItem
                    checked={settings.shuffle}
                    onCheckedChange={(v) => onChange({ shuffle: v === true })}
                    onSelect={(e) => e.preventDefault()}
                >
                    <Shuffle /> Aleatorio
                </DropdownMenuCheckboxItem>
                <DropdownMenuCheckboxItem
                    checked={settings.keepMix}
                    onCheckedChange={(v) => onChange({ keepMix: v === true })}
                    onSelect={(e) => e.preventDefault()}
                    title="La siguiente usa tu volumen, mute y solo actuales por tipo de pista (sin guardarlos en ella)"
                >
                    Mantener mi mezcla en la siguiente
                </DropdownMenuCheckboxItem>
                <DropdownMenuSeparator />
                <DropdownMenuLabel className="flex items-center gap-2">
                    <RepeatIcon className="size-4" /> Repetir
                </DropdownMenuLabel>
                <DropdownMenuRadioGroup value={settings.repeat} onValueChange={(v) => onChange({ repeat: v as RepeatMode })}>
                    {(['off', 'all', 'one'] as RepeatMode[]).map((r) => (
                        <DropdownMenuRadioItem key={r} value={r} onSelect={(e) => e.preventDefault()}>
                            {REPEAT_LABEL[r]}
                        </DropdownMenuRadioItem>
                    ))}
                </DropdownMenuRadioGroup>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

interface DrawerProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    playlist: PlaylistItem[];
    order: number[];
    currentId: number;
    nextId: number | null;
    preload: Preload | null;
    onPick: (id: number) => void;
}

/**
 * Lista de reproducción en un panel lateral. Se cierra con Esc o con clic fuera;
 * al abrirse se desplaza hasta la canción que suena.
 */
export function PlaylistDrawer({ open, onOpenChange, playlist, order, currentId, nextId, preload, onPick }: DrawerProps) {
    const currentRef = useRef<HTMLButtonElement | null>(null);

    useEffect(() => {
        if (!open) return;
        // Espera a que el panel esté montado y visible.
        const t = window.setTimeout(() => currentRef.current?.scrollIntoView({ block: 'center' }), 60);
        return () => window.clearTimeout(t);
    }, [open, currentId]);

    const byId = new Map(playlist.map((p) => [p.id, p]));

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent side="right" className="w-full gap-2 sm:max-w-md">
                <SheetHeader className="pb-0">
                    <SheetTitle>Lista de la carpeta · {positionLabel(order, currentId)}</SheetTitle>
                    <SheetDescription>Clic en una canción para ir a ella. Esc o clic fuera para cerrar.</SheetDescription>
                </SheetHeader>
                <ol className="min-h-0 flex-1 divide-y overflow-y-auto border-t" aria-label="Canciones en orden de reproducción">
                    {order.map((id, i) => {
                        const item = byId.get(id);
                        if (!item) return null;
                        const current = id === currentId;
                        const isNext = id === nextId && !current;
                        const loading = preload?.id === id ? preload.status : null;
                        return (
                            <li key={id}>
                                <button
                                    type="button"
                                    ref={current ? currentRef : undefined}
                                    onClick={() => {
                                        if (current) return;
                                        onOpenChange(false);
                                        onPick(id);
                                    }}
                                    aria-current={current ? 'true' : undefined}
                                    className={cn(
                                        'hover:bg-muted/60 flex w-full items-center gap-3 px-4 py-2 text-left text-sm',
                                        current && 'bg-muted font-semibold',
                                    )}
                                    title={current ? 'Suena ahora' : 'Ir a esta canción'}
                                >
                                    <span className="text-muted-foreground w-6 shrink-0 text-right tabular-nums">
                                        {current ? <Volume2 className="ml-auto size-4 text-[var(--mx-accent)]" aria-label="Suena ahora" /> : i + 1}
                                    </span>
                                    <span className="min-w-0 flex-1 truncate">{item.title}</span>
                                    {isNext && (
                                        <span className="text-muted-foreground flex shrink-0 items-center gap-1 text-xs">
                                            {loading === 'loading' && <LoaderCircle className="size-3 animate-spin" aria-hidden />}
                                            {loading === 'loading' ? 'precargando…' : loading === 'ready' ? 'siguiente · lista' : 'siguiente'}
                                            {loading === 'failed' && ' (no se pudo precargar)'}
                                        </span>
                                    )}
                                    {!item.separated && <span className="text-muted-foreground shrink-0 text-xs">original</span>}
                                    <span className="text-muted-foreground w-12 shrink-0 text-right text-xs tabular-nums">
                                        {formatDuration(item.duration)}
                                    </span>
                                </button>
                            </li>
                        );
                    })}
                </ol>
            </SheetContent>
        </Sheet>
    );
}
