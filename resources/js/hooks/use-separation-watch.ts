import { type LiveSong, type Song } from '@/types';
import { router } from '@inertiajs/react';
import axios from 'axios';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';

const POLL_MS = 2500;

export interface SeparationLive {
    status: Song['status'];
    progress: number | null;
    queuePosition: number | null;
}

const running = (s: Song['status']) => s === 'pending' || s === 'processing';

/**
 * Estado en vivo de la separación de UNA canción (para el mezclador).
 * Mientras esté en cola o separándose consulta /songs/status?id=… cada 2,5 s;
 * al terminar recarga la página para cargar las pistas nuevas (y el recuadro
 * de la guitarra), y si falla o se cancela, recarga solo los datos de la canción.
 */
export function useSeparationWatch(songId: number, initial: Song['status']): SeparationLive {
    const [live, setLive] = useState<SeparationLive>({ status: initial, progress: null, queuePosition: null });

    // Datos nuevos del servidor (por ejemplo, tras pedir la separación): mandan.
    useEffect(() => setLive({ status: initial, progress: null, queuePosition: null }), [initial]);

    const active = running(live.status);
    useEffect(() => {
        if (!active) return;
        let stop = false;
        const poll = async () => {
            try {
                const { data } = await axios.get<{ songs: LiveSong[] }>(route('songs.status', { id: songId }), {
                    headers: { Accept: 'application/json' },
                });
                const s = data.songs.find((x) => x.id === songId);
                if (stop || !s) return;
                setLive({ status: s.status, progress: s.progress, queuePosition: s.queue_position });
                if (s.status === 'ready') {
                    stop = true;
                    toast.success('Separación terminada. Cargando las pistas…');
                    window.setTimeout(() => window.location.reload(), 800);
                } else if (!running(s.status)) {
                    router.reload({ only: ['song'] });
                }
            } catch {
                // sin conexión un momento: se vuelve a intentar en el siguiente ciclo
            }
        };
        void poll();
        const id = window.setInterval(() => void poll(), POLL_MS);
        return () => {
            stop = true;
            window.clearInterval(id);
        };
    }, [active, songId]);

    return live;
}
