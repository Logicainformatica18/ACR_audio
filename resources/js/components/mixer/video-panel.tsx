import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import axios, { AxiosError } from 'axios';
import { Download, Eye, EyeOff, LoaderCircle, Maximize, RotateCcw, Video } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

export interface SongVideo {
    status: 'pending' | 'processing' | 'ready' | 'failed' | 'canceled' | null;
    url: string | null;
    height: number | null;
    error: string | null;
    /** ¿Está activada la descarga de videos (YOUTUBE_VIDEO)? */
    enabled: boolean;
}

interface Props {
    songId: number;
    video: SongVideo | null;
    /** Elemento <video> listo (o null al ocultarlo): la página lo sincroniza con el audio. */
    onElement: (el: HTMLVideoElement | null) => void;
}

const SHOW_KEY = 'acr.mixer.video';

function readShow(): boolean {
    try {
        return window.localStorage.getItem(SHOW_KEY) !== '0';
    } catch {
        return true;
    }
}

/**
 * Video de YouTube arriba del mezclador, sin sonido y sincronizado con el audio.
 * Las canciones subidas como archivo no tienen (no se muestra nada).
 */
export function VideoPanel({ songId, video, onElement }: Props) {
    const [show, setShow] = useState(readShow);
    const [busy, setBusy] = useState(false);
    const box = useRef<HTMLDivElement>(null);
    const status = video?.status ?? null;

    const toggle = () =>
        setShow((s) => {
            try {
                window.localStorage.setItem(SHOW_KEY, s ? '0' : '1');
            } catch {
                /* solo esta visita */
            }
            return !s;
        });

    // Mientras se descarga, se consulta cada 4 s; al terminar aparece solo.
    useEffect(() => {
        if (status !== 'pending' && status !== 'processing') return;
        const timer = window.setInterval(async () => {
            try {
                const { data } = await axios.get<{ songs: { video_status: string | null }[] }>(route('songs.status', { id: songId }), {
                    headers: { Accept: 'application/json' },
                });
                const now = data.songs[0]?.video_status ?? null;
                if (now !== 'pending' && now !== 'processing') router.reload({ only: ['video'] });
            } catch {
                /* se reintenta en el siguiente ciclo */
            }
        }, 4000);
        return () => window.clearInterval(timer);
    }, [status, songId]);

    if (!video) return null; // subida desde el PC: como siempre
    if (!video.url && !video.enabled) return null;

    const request = async () => {
        setBusy(true);
        try {
            await axios.post(route('songs.video.request', songId), {}, { headers: { Accept: 'application/json' } });
            toast.success('Video en la cola de descargas.');
            router.reload({ only: ['video'] });
        } catch (err) {
            toast.error((err as AxiosError<{ message?: string }>).response?.data?.message ?? 'No se pudo pedir el video.');
        } finally {
            setBusy(false);
        }
    };

    if (!video.url) {
        return (
            <div className="text-muted-foreground flex flex-wrap items-center gap-2 rounded-xl border border-dashed px-3 py-2 text-sm">
                <Video className="size-4 shrink-0" aria-hidden />
                {status === 'pending' || status === 'processing' ? (
                    <>
                        <LoaderCircle className="size-4 animate-spin" aria-hidden />
                        {status === 'pending' ? 'Video en la cola de descargas…' : 'Descargando el video de YouTube…'}
                    </>
                ) : status === 'failed' ? (
                    <>
                        <span className="text-red-700 dark:text-red-400">No se pudo descargar el video: {video.error}</span>
                        <Button size="sm" variant="outline" disabled={busy} onClick={request}>
                            <RotateCcw /> Reintentar
                        </Button>
                    </>
                ) : (
                    <>
                        Esta canción aún no tiene su video.
                        <Button size="sm" variant="outline" disabled={busy} onClick={request}>
                            <Download /> Descargar video
                        </Button>
                    </>
                )}
            </div>
        );
    }

    return (
        <section aria-label="Video de YouTube" className="space-y-2">
            <div className="flex items-center gap-2">
                <Button size="sm" variant="ghost" onClick={toggle} aria-pressed={show} title={show ? 'Ocultar el video' : 'Mostrar el video'}>
                    {show ? <EyeOff /> : <Eye />} {show ? 'Ocultar video' : 'Mostrar video'}
                </Button>
                {show && (
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={() =>
                            void box.current?.requestFullscreen?.().catch(() => toast.error('El navegador no permitió la pantalla completa.'))
                        }
                        title="Pantalla completa (Esc para salir; la barra espaciadora sigue pausando)"
                    >
                        <Maximize /> Pantalla completa
                    </Button>
                )}
            </div>
            {show && (
                <div
                    ref={box}
                    className={cn(
                        'overflow-hidden rounded-xl bg-black',
                        '[&:fullscreen]:flex [&:fullscreen]:items-center [&:fullscreen]:rounded-none',
                    )}
                >
                    <video
                        ref={onElement}
                        src={video.url}
                        muted
                        playsInline
                        preload="auto"
                        disablePictureInPicture
                        className="mx-auto aspect-video max-h-[45vh] w-full object-contain [:fullscreen_&]:h-full [:fullscreen_&]:max-h-none"
                        aria-label="Video sincronizado con la canción (sin sonido)"
                        onLoadedMetadata={(e) => onElement(e.currentTarget)}
                    />
                </div>
            )}
        </section>
    );
}
