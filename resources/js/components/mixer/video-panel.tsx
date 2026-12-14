import { Button } from '@/components/ui/button';
import { clickGate, HINT_MS, isDrag } from '@/lib/mixer/video-click';
import { adoptGhost, isGhost } from '@/lib/mixer/video-handoff';
import { cornerStyle, nearestCorner, readVideoPrefs, saveVideoPrefs, type VideoPrefs } from '@/lib/mixer/video-layout';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import axios, { AxiosError } from 'axios';
import { Download, Eye, EyeOff, LoaderCircle, Maximize, Pause, PictureInPicture2, Play, RotateCcw, Scaling, Undo2, Video } from 'lucide-react';
import { useCallback, useEffect, useRef, useState, type PointerEvent as ReactPointerEvent } from 'react';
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
    /** ¿Suena el mezclador? (el botón central muestra ▶ en pausa). */
    playing: boolean;
    /** Reproducir/pausar el mismo reproductor que la barra (audio y video juntos). */
    onToggle: () => void;
}

/** Clases del <video> (aquí, en texto, para que Tailwind las genere: el elemento se crea a mano). */
const VIDEO_CLASS = 'mx-auto block aspect-video w-full max-h-[25vh] object-contain lg:max-h-none [:fullscreen_&]:h-full [:fullscreen_&]:max-h-none';

/**
 * Video de YouTube a la derecha de las pistas (arriba en pantallas angostas),
 * sin sonido y sincronizado con el audio: pequeño, mediano, pantalla completa,
 * flotante (se arrastra a una esquina) u oculto. Las canciones subidas como
 * archivo no tienen (no se muestra nada).
 */
export function VideoPanel({ songId, video, onElement, playing, onToggle }: Props) {
    const [prefs, setPrefsState] = useState<VideoPrefs>(readVideoPrefs);
    const [busy, setBusy] = useState(false);
    const [drag, setDrag] = useState<{ x: number; y: number } | null>(null);
    const box = useRef<HTMLDivElement>(null);
    const host = useRef<HTMLDivElement>(null);
    /** Se entró en pantalla completa con el botón de tamaño: al salir, vuelve a pequeño. */
    const cycledFull = useRef(false);
    /** El último gesto sobre el video flotante fue un arrastre: ese clic no reproduce. */
    const dragged = useRef(false);
    /** ⏸ visible un momento al mover el mouse durante la reproducción. */
    const [hint, setHint] = useState(false);
    const hintTimer = useRef(0);
    const toggleRef = useRef(onToggle);
    toggleRef.current = onToggle;
    const [gate] = useState(() =>
        clickGate(
            () => toggleRef.current(),
            () => {
                if (document.fullscreenElement) void document.exitFullscreen().catch(() => {});
                else void box.current?.requestFullscreen?.().catch(() => toast.error('El navegador no permitió la pantalla completa.'));
            },
        ),
    );
    useEffect(
        () => () => {
            gate.cancel();
            window.clearTimeout(hintTimer.current);
        },
        [gate],
    );
    const status = video?.status ?? null;
    const show = prefs.show;

    const setPrefs = useCallback((patch: Partial<VideoPrefs>) => {
        setPrefsState((p) => {
            const n = { ...p, ...patch };
            saveVideoPrefs(n);
            return n;
        });
    }, []);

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

    // Al salir de la pantalla completa a la que se llegó con el botón de tamaño: pequeño.
    useEffect(() => {
        const onChange = () => {
            if (!document.fullscreenElement && cycledFull.current) {
                cycledFull.current = false;
                setPrefs({ size: 'small' });
            }
        };
        document.addEventListener('fullscreenchange', onChange);
        return () => document.removeEventListener('fullscreenchange', onChange);
    }, [setPrefs]);

    // El <video> (sin sonido). Si la canción anterior dejó el suyo fundiéndose, se pone encima.
    const url = video?.url ?? null;
    useEffect(() => {
        const parent = host.current;
        if (!show || !url || !parent) return;
        const el = document.createElement('video');
        el.src = url;
        el.muted = true;
        el.playsInline = true;
        el.preload = 'auto';
        el.disablePictureInPicture = true;
        el.className = VIDEO_CLASS;
        el.setAttribute('aria-label', 'Video sincronizado con la canción (sin sonido)');
        const onMeta = () => onElement(el);
        el.addEventListener('loadedmetadata', onMeta);
        parent.appendChild(el);
        onElement(el);
        if (box.current) adoptGhost(box.current);
        return () => {
            el.removeEventListener('loadedmetadata', onMeta);
            onElement(null);
            if (isGhost(el)) return; // se está fundiendo con la siguiente canción: ya no es de esta página
            el.pause();
            el.removeAttribute('src');
            el.load();
            el.remove();
        };
    }, [show, url, onElement]);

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

    const fullscreen = () => void box.current?.requestFullscreen?.().catch(() => toast.error('El navegador no permitió la pantalla completa.'));

    /** Pequeño → mediano → pantalla completa → (al salir) pequeño. */
    const cycleSize = () => {
        if (prefs.size === 'small') setPrefs({ size: 'medium' });
        else {
            cycledFull.current = true;
            fullscreen();
        }
    };

    // ----- Arrastrar el video flotante a una esquina -----
    const startDrag = (e: ReactPointerEvent<HTMLDivElement>) => {
        if (!prefs.floating || e.button !== 0 || document.fullscreenElement) return;
        const rect = e.currentTarget.getBoundingClientRect();
        const dx = e.clientX - rect.left;
        const dy = e.clientY - rect.top;
        const x0 = e.clientX;
        const y0 = e.clientY;
        let moving = false;
        dragged.current = false;
        e.currentTarget.setPointerCapture(e.pointerId);
        const move = (ev: PointerEvent) => {
            if (!moving && !isDrag(ev.clientX - x0, ev.clientY - y0)) return;
            moving = true;
            setDrag({ x: ev.clientX - dx, y: ev.clientY - dy });
        };
        const up = (ev: PointerEvent) => {
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', up);
            setDrag(null);
            dragged.current = moving;
            if (!moving) return; // fue un clic: lo maneja onClick
            const cx = ev.clientX - dx + rect.width / 2;
            const cy = ev.clientY - dy + rect.height / 2;
            setPrefs({ corner: nearestCorner(cx, cy, window.innerWidth, window.innerHeight) });
        };
        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', up);
    };

    const aside = cn(
        'order-first w-full shrink-0 space-y-1.5 lg:sticky lg:top-20 lg:order-none',
        show && !prefs.floating && (prefs.size === 'small' ? 'lg:w-[380px]' : 'lg:w-[640px]'),
        (!show || prefs.floating) && 'lg:w-auto',
    );

    if (!video.url) {
        return (
            <aside aria-label="Video de YouTube" className={cn(aside, 'lg:w-[380px]')}>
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
            </aside>
        );
    }

    const floatPos = drag ? { left: drag.x, top: drag.y } : cornerStyle(prefs.corner);

    return (
        <aside aria-label="Video de YouTube" className={aside}>
            <div className="flex flex-wrap items-center gap-1">
                {show && !prefs.floating && (
                    <Button size="sm" variant="ghost" onClick={cycleSize} title="Pequeño → mediano → pantalla completa (Esc para salir)">
                        <Scaling /> {prefs.size === 'small' ? 'Pequeño' : 'Mediano'}
                    </Button>
                )}
                {show && (
                    <Button
                        size="sm"
                        variant={prefs.floating ? 'secondary' : 'ghost'}
                        aria-pressed={prefs.floating}
                        onClick={() => setPrefs({ floating: !prefs.floating })}
                        title={prefs.floating ? 'Volver a ponerlo junto a las pistas' : 'Video flotante: arrástralo a cualquier esquina'}
                    >
                        {prefs.floating ? <Undo2 /> : <PictureInPicture2 />} {prefs.floating ? 'Acoplar' : 'Flotante'}
                    </Button>
                )}
                {show && (
                    <Button
                        size="icon"
                        variant="ghost"
                        className="size-8"
                        onClick={fullscreen}
                        aria-label="Pantalla completa"
                        title="Pantalla completa (Esc para salir; la barra espaciadora sigue pausando)"
                    >
                        <Maximize />
                    </Button>
                )}
                <Button
                    size={show ? 'icon' : 'sm'}
                    variant="ghost"
                    className={show ? 'size-8' : undefined}
                    onClick={() => setPrefs({ show: !show })}
                    aria-pressed={show}
                    aria-label={show ? 'Ocultar el video' : 'Mostrar el video'}
                    title={show ? 'Ocultar el video' : 'Mostrar el video'}
                >
                    {show ? <EyeOff /> : <Eye />}
                    {!show && 'Mostrar video'}
                </Button>
            </div>
            {show && (
                <div
                    ref={box}
                    onPointerDown={startDrag}
                    style={prefs.floating ? floatPos : undefined}
                    className={cn(
                        'relative overflow-hidden rounded-xl bg-black',
                        prefs.floating ? 'fixed z-50 w-[min(360px,60vw)] cursor-move touch-none shadow-2xl ring-1 ring-black/20' : 'cursor-pointer',
                        '[&:fullscreen]:flex [&:fullscreen]:w-auto [&:fullscreen]:cursor-auto [&:fullscreen]:items-center [&:fullscreen]:rounded-none',
                    )}
                    onClick={() => {
                        if (dragged.current) {
                            dragged.current = false; // soltar tras arrastrar no reproduce
                            return;
                        }
                        gate.click();
                    }}
                    onPointerMove={() => {
                        if (!playing) return;
                        setHint(true);
                        window.clearTimeout(hintTimer.current);
                        hintTimer.current = window.setTimeout(() => setHint(false), HINT_MS);
                    }}
                    title={
                        prefs.floating
                            ? 'Clic: reproducir o pausar. Doble clic: pantalla completa. Arrástralo a otra esquina.'
                            : 'Clic: reproducir o pausar. Doble clic: pantalla completa.'
                    }
                >
                    {/* El <video> se crea a mano (ver el efecto): así puede quedarse fundiéndose al cambiar de canción. */}
                    <div ref={host} className="contents" />
                    {/* ▶ en pausa; ⏸ un momento al mover el mouse mientras suena. Encima del video que se funde (z 40). */}
                    <div
                        aria-hidden
                        className={cn(
                            'pointer-events-none absolute inset-0 z-[45] grid place-items-center transition-opacity duration-300',
                            !playing || hint ? 'opacity-100' : 'opacity-0',
                        )}
                    >
                        <span className="grid size-16 place-items-center rounded-full bg-black/45 text-white shadow-lg ring-1 ring-white/30 backdrop-blur-sm [:fullscreen_&]:size-24">
                            {playing ? (
                                <Pause className="size-8 fill-current [:fullscreen_&]:size-12" />
                            ) : (
                                <Play className="ml-1 size-8 fill-current [:fullscreen_&]:size-12" />
                            )}
                        </span>
                    </div>
                </div>
            )}
            {show && prefs.floating && <p className="text-muted-foreground hidden text-xs lg:block">El video está flotando.</p>}
        </aside>
    );
}
