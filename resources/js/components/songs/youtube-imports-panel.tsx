import { ConfirmDialog } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { type LiveSong, type YoutubeImportBatch } from '@/types';
import axios, { AxiosError } from 'axios';
import { Ban, CheckCircle2, ListVideo, Pause, Play, X } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

interface Props {
    imports: YoutubeImportBatch[];
    /** Canciones con su estado en vivo: el avance se cuenta con ellas. */
    songs: LiveSong[];
    onChanged: () => void;
}

const json = { headers: { Accept: 'application/json' } };

/**
 * Importaciones de listas de YouTube en marcha: avance ("12 de 50"), la que se
 * está descargando, cuántas fallaron, y Pausar / Reanudar / Cancelar pendientes.
 * Al terminar queda un resumen que se cierra con la X.
 */
export function YoutubeImportsPanel({ imports, songs, onChanged }: Props) {
    if (!imports.length) return null;
    return (
        <section aria-label="Importaciones de YouTube" className="space-y-2">
            {imports.map((batch) => (
                <BatchRow key={batch.id} batch={batch} songs={songs.filter((s) => s.youtube_import_id === batch.id)} onChanged={onChanged} />
            ))}
        </section>
    );
}

function BatchRow({ batch, songs, onChanged }: { batch: YoutubeImportBatch; songs: LiveSong[]; onChanged: () => void }) {
    const [busy, setBusy] = useState(false);
    const [confirmCancel, setConfirmCancel] = useState(false);

    const total = songs.length;
    if (!total) return null;
    const count = (...st: LiveSong['download_status'][]) => songs.filter((s) => st.includes(s.download_status)).length;
    const ready = count('ready');
    const failed = count('failed');
    const canceled = count('canceled');
    const paused = count('paused');
    const pending = count('pending');
    const done = ready + failed + canceled;
    const current = songs.find((s) => s.download_status === 'processing');
    const finished = done === total;
    const pct = Math.round((done / total) * 100);

    const post = async (name: 'youtube.imports.pause' | 'youtube.imports.resume' | 'youtube.imports.cancel' | 'youtube.imports.dismiss') => {
        setBusy(true);
        try {
            const { data } = await axios.post<{ message?: string }>(route(name, batch.id), {}, json);
            if (data.message) toast.success(data.message);
            onChanged();
        } catch (err) {
            toast.error((err as AxiosError<{ message?: string }>).response?.data?.message ?? 'No se pudo completar la acción.');
        } finally {
            setBusy(false);
            setConfirmCancel(false);
        }
    };

    let state: string;
    if (finished) state = failed ? `Terminada: ${ready} descargadas, ${failed} con error.` : `Terminada: ${ready} descargadas.`;
    else if (current) state = `Descargando «${current.title}» ${current.download_progress}%`;
    else if (paused && !pending) state = 'En pausa.';
    else state = 'Esperando turno en la cola de descargas…';

    return (
        <div className="bg-card space-y-2 rounded-xl border p-3">
            <div className="flex flex-wrap items-center gap-2">
                {finished ? (
                    <CheckCircle2 className="size-4 shrink-0 text-emerald-600" aria-hidden />
                ) : (
                    <ListVideo className="size-4 shrink-0 text-red-600" aria-hidden />
                )}
                <p className="min-w-0 flex-1 basis-48 truncate text-sm font-medium" title={batch.title}>
                    {batch.title}
                </p>
                <span className="text-sm tabular-nums" aria-live="polite">
                    {done} de {total}
                </span>
                {!finished && (batch.paused || (paused > 0 && !pending)) ? (
                    <Button size="sm" variant="outline" disabled={busy} onClick={() => post('youtube.imports.resume')}>
                        <Play /> Reanudar
                    </Button>
                ) : (
                    !finished &&
                    pending > 0 && (
                        <Button size="sm" variant="outline" disabled={busy} onClick={() => post('youtube.imports.pause')}>
                            <Pause /> Pausar
                        </Button>
                    )
                )}
                {!finished && pending + paused > 0 && (
                    <Button size="sm" variant="ghost" disabled={busy} onClick={() => setConfirmCancel(true)}>
                        <Ban /> Cancelar pendientes
                    </Button>
                )}
                {finished && (
                    <Button size="icon" variant="ghost" disabled={busy} onClick={() => post('youtube.imports.dismiss')} aria-label="Cerrar resumen">
                        <X />
                    </Button>
                )}
            </div>
            <div
                className="bg-muted h-1.5 overflow-hidden rounded-full"
                role="progressbar"
                aria-label={`Avance de la lista ${batch.title}`}
                aria-valuemin={0}
                aria-valuemax={total}
                aria-valuenow={done}
            >
                <div
                    className={finished ? 'h-full bg-emerald-500' : 'h-full bg-red-500 transition-[width] duration-500'}
                    style={{ width: `${Math.max(2, pct)}%` }}
                />
            </div>
            <p className="text-muted-foreground text-xs">
                {state}
                {!finished && failed > 0 && ` · ${failed} con error (se saltaron; puedes reintentarlas en cada canción)`}
                {canceled > 0 && ` · ${canceled} canceladas`}
                {!finished && paused > 0 && ` · ${paused} en pausa`}
            </p>
            <ConfirmDialog
                open={confirmCancel}
                onOpenChange={setConfirmCancel}
                title="¿Cancelar las descargas pendientes?"
                description={`Se cancelarán ${pending + paused} canciones de «${batch.title}» que aún no se descargaron. La que se está descargando ahora termina. Podrás reintentarlas una por una.`}
                confirmLabel="Cancelar pendientes"
                cancelLabel="Volver"
                destructive
                processing={busy}
                onConfirm={() => post('youtube.imports.cancel')}
            />
        </div>
    );
}
