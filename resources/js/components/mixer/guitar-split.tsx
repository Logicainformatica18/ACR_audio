import { Button } from '@/components/ui/button';
import axios, { AxiosError } from 'axios';
import { Guitar, LoaderCircle, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';

export interface GuitarState {
    status: 'pending' | 'processing' | 'ready' | 'failed' | 'canceled';
    mode: string | null;
    progress: number | null;
    error: string | null;
}

export interface GuitarInfo {
    state: GuitarState | null;
    can_split: boolean;
    modes: { value: string; label: string }[];
    default_mode: string;
}

const jsonHeaders = { headers: { Accept: 'application/json' } };
const box = 'bg-card flex flex-wrap items-center justify-between gap-2 rounded-lg border px-3 py-2 text-sm';

/**
 * Guitarra solista / rítmica en el mezclador: pedir la división de la pista de
 * guitarra (canciones ya separadas), ver su avance y cancelarla. Al terminar
 * recarga la página para cargar las dos pistas nuevas.
 */
export function GuitarSplit({ songId, info }: { songId: number; info: GuitarInfo }) {
    const [state, setState] = useState<GuitarState | null>(info.state);
    const [mode, setMode] = useState(info.default_mode);
    const [sending, setSending] = useState(false);
    const busy = state?.status === 'pending' || state?.status === 'processing';

    useEffect(() => {
        if (!busy) return;
        const id = window.setInterval(async () => {
            try {
                const { data } = await axios.get<{ guitar: GuitarState | null }>(route('songs.guitars.show', songId), jsonHeaders);
                setState(data.guitar);
                if (data.guitar?.status === 'ready') {
                    toast.success('Guitarra dividida en solista y rítmica. Cargando las pistas nuevas…');
                    window.setTimeout(() => window.location.reload(), 800);
                }
            } catch {
                // sin conexión un momento: se vuelve a intentar en el siguiente ciclo
            }
        }, 2000);
        return () => window.clearInterval(id);
    }, [busy, songId]);

    const request = async () => {
        setSending(true);
        try {
            const { data } = await axios.post<{ guitar: GuitarState }>(route('songs.guitars.store', songId), { mode }, jsonHeaders);
            setState(data.guitar);
        } catch (e) {
            toast.error((e as AxiosError<{ message?: string }>).response?.data?.message ?? 'No se pudo poner en cola.');
        } finally {
            setSending(false);
        }
    };

    const cancel = async () => {
        try {
            const { data } = await axios.post<{ guitar: GuitarState }>(route('songs.guitars.cancel', songId), {}, jsonHeaders);
            setState(data.guitar);
        } catch (e) {
            toast.error((e as AxiosError<{ message?: string }>).response?.data?.message ?? 'No se pudo cancelar.');
        }
    };

    if (busy) {
        return (
            <div className={box} role="status">
                <span className="text-muted-foreground flex items-center gap-2">
                    <LoaderCircle className="size-4 animate-spin" />
                    {state?.status === 'pending'
                        ? 'Guitarra solista y rítmica: en cola (empieza cuando la GPU quede libre; necesita iniciar.bat abierto).'
                        : `Dividiendo la guitarra en solista y rítmica… ${state?.progress ?? 0} %`}
                </span>
                <Button size="sm" variant="ghost" onClick={() => void cancel()}>
                    <X /> Cancelar
                </Button>
            </div>
        );
    }

    if (!info.can_split) return null;

    return (
        <div className={box}>
            <span className="text-muted-foreground">
                {state?.status === 'failed' ? (
                    <span className="text-red-700 dark:text-red-400">No se pudo dividir la guitarra: {state.error}</span>
                ) : (
                    'Separar la guitarra en solista y rítmica (las demás pistas y sus ajustes no cambian).'
                )}
            </span>
            <span className="flex w-full min-w-0 flex-wrap items-center gap-2 sm:w-auto">
                <select
                    aria-label="Cómo dividir la guitarra"
                    className="border-input bg-background h-8 w-full min-w-0 rounded-md border px-2 text-sm sm:w-auto sm:max-w-xs"
                    value={mode}
                    onChange={(e) => setMode(e.target.value)}
                >
                    {info.modes.map((m) => (
                        <option key={m.value} value={m.value}>
                            {m.label}
                        </option>
                    ))}
                </select>
                <Button size="sm" variant="outline" onClick={() => void request()} disabled={sending}>
                    <Guitar /> {state?.status === 'failed' ? 'Reintentar' : 'Dividir guitarra'}
                </Button>
            </span>
        </div>
    );
}
