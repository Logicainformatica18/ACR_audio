import {
    applyMix,
    dropDeck,
    handOff,
    isRetiring,
    MANUAL_CROSSFADE_MAX,
    neighbor,
    playOrder,
    PRELOAD_LEAD,
    preloadDeck,
    readSettings,
    requestAutoplay,
    resetShuffle,
    retire,
    saveSettings,
    stopRetiring,
    takeBack,
    unretire,
    type ContinuousSettings,
    type Deck,
    type PlaylistItem,
} from '@/lib/mixer/continuous';
import { type MixerEngine } from '@/lib/mixer/engine';
import { router } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useRef, useState, type MutableRefObject } from 'react';

interface Args {
    songId: number;
    playlist: PlaylistItem[];
    engineRef: MutableRefObject<MixerEngine | null>;
    ready: boolean;
    playing: boolean;
    masterVolume: number;
    /** Tipo de cada pista de esta canción (id → stem), para heredar la mezcla. */
    stems: Map<number, string>;
    /** Justo antes de abrir la siguiente: `fade` = segundos de crossfade que quedan (para fundir el video). */
    onLeave?: (fade: number) => void;
}

export interface Preload {
    id: number;
    status: Deck['status'];
}

const TICK_MS = 250;

/**
 * Reproducción continua en la página del mezclador: precarga la siguiente,
 * programa el crossfade en el reloj del AudioContext (sin huecos) y abre la
 * página de la siguiente, que adopta el deck ya sonando.
 */
export function useContinuous({ songId, playlist, engineRef, ready, playing, masterVolume, stems, onLeave }: Args) {
    const onLeaveRef = useRef(onLeave);
    onLeaveRef.current = onLeave;
    const [settings, setSettingsState] = useState<ContinuousSettings>(readSettings);
    const settingsRef = useRef(settings);
    settingsRef.current = settings;

    const update = useCallback((patch: Partial<ContinuousSettings>) => {
        if ('shuffle' in patch) resetShuffle();
        setSettingsState((s) => {
            const n = { ...s, ...patch };
            saveSettings(n);
            return n;
        });
    }, []);

    const order = useMemo(
        () =>
            playOrder(
                playlist.map((p) => p.id),
                settings.shuffle,
                songId,
            ),
        [playlist, settings.shuffle, songId],
    );
    /** Siguiente automática (respeta «repetir una»). */
    const nextAuto = neighbor(order, songId, 1, settings.repeat);
    /** Botones: «repetir una» no los bloquea en la misma canción. */
    const manualRepeat = settings.repeat === 'all' ? 'all' : 'off';
    const nextId = neighbor(order, songId, 1, manualRepeat);
    const prevId = neighbor(order, songId, -1, manualRepeat);

    const deckRef = useRef<Deck | null>(null);
    const [preload, setPreload] = useState<Preload | null>(null);
    const navTimer = useRef(0);
    const navigating = useRef(false);
    /** Cambio programado aún sin abrir la página siguiente (se puede deshacer). */
    const pending = useRef<{ deck: Deck; from: MixerEngine } | null>(null);
    const bounds = useRef<{ engine: MixerEngine; sig: string; b: { start: number; end: number } } | null>(null);

    const ensureDeck = useCallback(
        (id: number): Deck => {
            const cur = deckRef.current;
            if (cur && cur.songId === id) return cur;
            dropDeck(cur);
            const d = preloadDeck(id, masterVolume);
            deckRef.current = d;
            setPreload({ id, status: 'loading' });
            void d.ready.then(() => {
                if (deckRef.current === d) setPreload({ id, status: d.status });
            });
            return d;
        },
        [masterVolume],
    );

    /** Mezcla actual con el tipo de cada pista (para «mantener mi mezcla»). */
    const inheritSource = useCallback(
        (engine: MixerEngine) =>
            settingsRef.current.keepMix
                ? engine.mixState().map((t) => ({ stem: stems.get(t.id) ?? '', volume: t.volume, muted: t.muted, solo: t.solo }))
                : null,
        [stems],
    );

    const visit = useCallback((id: number) => {
        navigating.current = true;
        router.visit(route('songs.show', id));
    }, []);

    /**
     * Programa el cambio: la siguiente entra en `tStart` subiendo durante `xf` s
     * mientras la actual baja (igual potencia); con xf = 0, corte exacto en tStart.
     * La página siguiente se abre al empezar el cambio.
     */
    const transition = useCallback(
        (deck: Deck, tStart: number, xf: number) => {
            const cur = engineRef.current;
            applyMix(deck, cur ? inheritSource(cur) : null);
            const nb = deck.engine.musicBounds();
            deck.engine.fade('in', tStart, xf);
            void deck.engine.play(tStart, nb.start);
            deck.scheduled = true;
            if (cur) {
                cur.fade('out', tStart, xf);
                retire(cur, tStart + xf);
            }
            handOff(deck);
            deckRef.current = null;
            pending.current = cur ? { deck, from: cur } : null;
            const ctx = deck.engine.ctx;
            window.clearTimeout(navTimer.current);
            navTimer.current = window.setTimeout(
                () => {
                    pending.current = null;
                    onLeaveRef.current?.(xf);
                    visit(deck.songId);
                },
                Math.max(0, (tStart - ctx.currentTime) * 1000),
            );
        },
        [engineRef, inheritSource, visit],
    );

    /**
     * Pausa o salto en la canción actual: si el cambio estaba programado pero aún
     * no empezó, se deshace (la siguiente queda precargada, en silencio).
     * Si ya empezó (estamos en la página de la nueva), se corta la que se despedía.
     */
    const cancelTransition = useCallback((stopOld = true) => {
        const p = pending.current;
        if (p) {
            window.clearTimeout(navTimer.current);
            pending.current = null;
            takeBack(p.deck);
            p.deck.engine.pause();
            p.deck.engine.clearFade();
            p.deck.scheduled = false;
            deckRef.current = p.deck;
            unretire(p.from);
            p.from.clearFade();
        }
        if (stopOld) stopRetiring();
    }, []);

    /** Final real de la música de esta canción con la mezcla actual (se calcula poco). */
    const musicBounds = useCallback((engine: MixerEngine) => {
        const sig = JSON.stringify([engine.mixState(), engine.end]);
        const c = bounds.current;
        if (c && c.engine === engine && c.sig === sig) return c.b;
        const b = engine.musicBounds();
        bounds.current = { engine, sig, b };
        return b;
    }, []);

    // Vigila el final mientras suena: precarga y programa el cambio.
    useEffect(() => {
        if (!ready || !playing || !settings.enabled || nextAuto === null) return;
        const timer = window.setInterval(() => {
            const cur = engineRef.current;
            if (!cur || !cur.playing || navigating.current || pending.current || isRetiring(cur)) return;
            const b = musicBounds(cur);
            const pos = cur.now();
            const remaining = b.end - pos;
            const xfSetting = settingsRef.current.crossfade;

            if (nextAuto === songId) {
                // Repetir una: vuelve al principio de la música.
                if (remaining <= 0.06) cur.seek(b.start);
                return;
            }
            if (remaining <= xfSetting + PRELOAD_LEAD) ensureDeck(nextAuto);
            const d = deckRef.current;
            if (d && d.songId === nextAuto && d.status === 'ready' && !d.scheduled && remaining <= xfSetting + 1.2) {
                const tEnd = cur.timeOf(b.end);
                if (tEnd === null) return;
                const xf = Math.min(xfSetting, Math.max(0, remaining - 0.15));
                transition(d, tEnd - xf, xf);
            }
        }, TICK_MS);
        return () => window.clearInterval(timer);
    }, [ready, playing, settings.enabled, nextAuto, songId, engineRef, ensureDeck, musicBounds, transition]);

    /** Saltar a una canción (Anterior / Siguiente / clic en la lista). */
    const goTo = useCallback(
        async (id: number) => {
            if (id === songId || navigating.current) return;
            cancelTransition();
            const cur = engineRef.current;
            const wasPlaying = !!cur?.playing;
            const d = deckRef.current && deckRef.current.songId === id && deckRef.current.status === 'ready' ? deckRef.current : null;
            if (d && wasPlaying) {
                transition(d, d.engine.ctx.currentTime + 0.05, Math.min(settingsRef.current.crossfade, MANUAL_CROSSFADE_MAX));
            } else if (d) {
                applyMix(d, cur ? inheritSource(cur) : null);
                handOff(d);
                deckRef.current = null;
                visit(id);
            } else {
                if (wasPlaying) requestAutoplay(id);
                visit(id);
            }
        },
        [songId, engineRef, cancelTransition, transition, inheritSource, visit],
    );

    /** La canción llegó al final sin cambio programado (p. ej. la siguiente aún cargaba). */
    const handleEnded = useCallback(async () => {
        if (!settingsRef.current.enabled || nextAuto === null || navigating.current) return;
        const cur = engineRef.current;
        if (nextAuto === songId) {
            if (cur) void cur.play(undefined, cur.musicBounds().start);
            return;
        }
        const d = deckRef.current && deckRef.current.songId === nextAuto ? deckRef.current : null;
        if (d) {
            await d.ready;
            if (d.status === 'ready' && deckRef.current === d) {
                transition(d, d.engine.ctx.currentTime + 0.05, 0);
                return;
            }
        }
        requestAutoplay(nextAuto);
        visit(nextAuto);
    }, [nextAuto, songId, engineRef, transition, visit]);

    // Al salir de la página sin cambiar de canción: se suelta la precargada.
    useEffect(
        () => () => {
            // Cambio programado pero sales a otra página: no debe sonar la siguiente.
            if (pending.current && !navigating.current) {
                const d = pending.current.deck;
                cancelTransition();
                deckRef.current = d;
            }
            window.clearTimeout(navTimer.current);
            dropDeck(deckRef.current);
            deckRef.current = null;
        },
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [],
    );

    return { settings, update, order, nextId, prevId, nextAuto, preload, goTo, handleEnded, cancelTransition, navigating };
}
