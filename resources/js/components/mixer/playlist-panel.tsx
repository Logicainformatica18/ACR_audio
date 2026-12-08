import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Switch } from '@/components/ui/switch';
import { formatDuration } from '@/lib/format';
import { CROSSFADE_MAX, type ContinuousSettings, type PlaylistItem, type RepeatMode } from '@/lib/mixer/continuous';
import { type Preload } from '@/lib/mixer/use-continuous';
import { cn } from '@/lib/utils';
import { ChevronDown, ListMusic, LoaderCircle, Repeat, Repeat1, Shuffle, Volume2 } from 'lucide-react';
import { useState } from 'react';

interface Props {
    playlist: PlaylistItem[];
    /** Orden de reproducción (el de la lista o el aleatorio). */
    order: number[];
    currentId: number;
    nextId: number | null;
    preload: Preload | null;
    settings: ContinuousSettings;
    onChange: (patch: Partial<ContinuousSettings>) => void;
    onPick: (id: number) => void;
}

const OPEN_KEY = 'acr.mixer.playlistOpen';

const REPEAT: Record<RepeatMode, { next: RepeatMode; label: string }> = {
    off: { next: 'all', label: 'Repetir: no' },
    all: { next: 'one', label: 'Repetir: toda la lista' },
    one: { next: 'off', label: 'Repetir: esta canción' },
};

function readOpen(): boolean {
    try {
        return window.localStorage.getItem(OPEN_KEY) !== '0';
    } catch {
        return true;
    }
}

/**
 * Lista de reproducción de la carpeta: reproducción continua, aleatorio,
 * repetir, duración del crossfade y la lista con la que suena y la siguiente.
 */
export function PlaylistPanel({ playlist, order, currentId, nextId, preload, settings, onChange, onPick }: Props) {
    const [open, setOpen] = useState(readOpen);
    const toggleOpen = () =>
        setOpen((o) => {
            try {
                window.localStorage.setItem(OPEN_KEY, o ? '0' : '1');
            } catch {
                /* solo esta visita */
            }
            return !o;
        });

    if (playlist.length < 2) return null; // sola en su carpeta: no hay a qué pasar

    const byId = new Map(playlist.map((p) => [p.id, p]));
    const position = order.indexOf(currentId) + 1;
    const repeat = REPEAT[settings.repeat];
    const RepeatIcon = settings.repeat === 'one' ? Repeat1 : Repeat;

    return (
        <section aria-label="Lista de reproducción" className="bg-card rounded-xl border">
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2 p-3">
                <button
                    type="button"
                    onClick={toggleOpen}
                    aria-expanded={open}
                    className="flex min-w-0 items-center gap-2 text-sm font-medium"
                    title={open ? 'Ocultar la lista' : 'Mostrar la lista'}
                >
                    <ListMusic className="size-4 shrink-0" aria-hidden />
                    <span>
                        Lista de la carpeta · {position} de {order.length}
                    </span>
                    <ChevronDown className={cn('size-4 transition-transform', open && 'rotate-180')} aria-hidden />
                </button>

                <label className="flex items-center gap-2 text-sm">
                    <Switch checked={settings.enabled} onCheckedChange={(v) => onChange({ enabled: v })} aria-label="Reproducción continua" />
                    Reproducción continua
                </label>

                <Button
                    size="sm"
                    variant={settings.shuffle ? 'secondary' : 'ghost'}
                    aria-pressed={settings.shuffle}
                    onClick={() => onChange({ shuffle: !settings.shuffle })}
                    title="Orden aleatorio"
                >
                    <Shuffle /> Aleatorio
                </Button>
                <Button
                    size="sm"
                    variant={settings.repeat === 'off' ? 'ghost' : 'secondary'}
                    onClick={() => onChange({ repeat: repeat.next })}
                    title={`${repeat.label} (clic para cambiar)`}
                    aria-label={repeat.label}
                >
                    <RepeatIcon /> {settings.repeat === 'off' ? 'Repetir' : settings.repeat === 'all' ? 'Repetir lista' : 'Repetir una'}
                </Button>

                <label
                    className="flex items-center gap-2 text-sm"
                    title="Unos segundos en que suenan las dos: la que termina baja y la siguiente sube"
                >
                    Crossfade
                    <input
                        type="range"
                        min={0}
                        max={CROSSFADE_MAX}
                        step={0.5}
                        value={settings.crossfade}
                        onChange={(e) => onChange({ crossfade: +e.target.value })}
                        className="w-28 accent-[var(--mx-accent)]"
                        aria-valuetext={settings.crossfade === 0 ? 'corte directo' : `${settings.crossfade} segundos`}
                    />
                    <span className="w-24 tabular-nums">
                        {settings.crossfade === 0 ? 'corte directo' : `${String(settings.crossfade).replace('.', ',')} s`}
                    </span>
                </label>

                <label
                    className="flex items-center gap-2 text-sm"
                    title="Si lo marcas, la siguiente usa tu volumen, mute y solo actuales por tipo de pista (sin guardarlos en ella). Si no, cada canción suena con su propia mezcla."
                >
                    <Checkbox checked={settings.keepMix} onCheckedChange={(v) => onChange({ keepMix: v === true })} />
                    Mantener mi mezcla en la siguiente
                </label>
            </div>

            {open && (
                <ol className="max-h-64 divide-y overflow-y-auto border-t" aria-label="Canciones en orden de reproducción">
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
                                    onClick={() => !current && onPick(id)}
                                    aria-current={current ? 'true' : undefined}
                                    className={cn(
                                        'hover:bg-muted/60 flex w-full items-center gap-3 px-3 py-1.5 text-left text-sm',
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
            )}
        </section>
    );
}
