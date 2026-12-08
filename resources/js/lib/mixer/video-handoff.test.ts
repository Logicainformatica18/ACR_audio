import { startPlayback, takeAutoplay } from '@/lib/mixer/continuous';
import { adoptGhost, dropGhost, handOffVideo, isGhost } from '@/lib/mixer/video-handoff';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

/** DOM mínimo (las pruebas corren sin navegador): solo lo que usa video-handoff. */
interface FakeEl {
    style: Record<string, string>;
    children: FakeEl[];
    parent: FakeEl | null;
    isConnected: boolean;
    readyState: number;
    offsetWidth: number;
    attrs: Record<string, string>;
    paused: boolean;
    appendChild(c: FakeEl): FakeEl;
    remove(): void;
    setAttribute(k: string, v: string): void;
    removeAttribute(k: string): void;
    getBoundingClientRect(): { left: number; top: number; width: number; height: number };
    pause(): void;
    load(): void;
}

function el(): FakeEl {
    const e: FakeEl = {
        style: {},
        children: [],
        parent: null,
        isConnected: true,
        readyState: 4,
        offsetWidth: 100,
        attrs: { src: 'video.mp4' },
        paused: false,
        appendChild(c) {
            c.remove();
            c.parent = e;
            e.children.push(c);
            return c;
        },
        remove() {
            if (e.parent) e.parent.children = e.parent.children.filter((x) => x !== e);
            e.parent = null;
        },
        setAttribute(k, v) {
            e.attrs[k] = v;
        },
        removeAttribute(k) {
            delete e.attrs[k];
        },
        getBoundingClientRect: () => ({ left: 10, top: 20, width: 640, height: 360 }),
        pause() {
            e.paused = true;
        },
        load() {},
    };
    return e;
}

const g = globalThis as unknown as Record<string, unknown>;
let body: FakeEl;

beforeEach(() => {
    body = el();
    g.document = { createElement: () => el(), body };
    g.window = { setTimeout: () => 1, clearTimeout: () => {} };
    g.getComputedStyle = (x: FakeEl) => ({ opacity: x.style.opacity ?? '1' });
});

afterEach(() => {
    dropGhost();
    delete g.document;
    delete g.window;
    delete g.getComputedStyle;
});

describe('crossfade de video', () => {
    it('el video que termina queda flotando en su sitio y se desvanece durante el crossfade', () => {
        const video = el();
        handOffVideo(video as unknown as HTMLVideoElement, 6);
        expect(isGhost(video as unknown as HTMLVideoElement)).toBe(true);
        const wrap = body.children[0];
        expect(wrap.children[0]).toBe(video);
        expect(wrap.style).toMatchObject({
            position: 'fixed',
            left: '10px',
            top: '20px',
            width: '640px',
            transition: 'opacity 6s linear',
            opacity: '0',
        });
    });

    it('la página siguiente lo pone encima de su video y termina el fundido', () => {
        const video = el();
        handOffVideo(video as unknown as HTMLVideoElement, 6);
        const box = el();
        adoptGhost(box as unknown as HTMLElement);
        const wrap = box.children[0];
        expect(wrap.children[0]).toBe(video);
        expect(wrap.style.position).toBe('absolute');
        expect(wrap.style.opacity).toBe('0');
        expect(parseFloat(wrap.style.transition.replace('opacity ', ''))).toBeGreaterThan(5);
        dropGhost();
        expect(box.children).toHaveLength(0);
        expect(video.paused).toBe(true);
        expect(video.attrs.src).toBeUndefined();
    });

    it('con crossfade 0 (corte directo) o sin video visible no hay fundido', () => {
        const video = el();
        handOffVideo(video as unknown as HTMLVideoElement, 0);
        expect(isGhost(video as unknown as HTMLVideoElement)).toBe(false);
        const hidden = el();
        hidden.getBoundingClientRect = () => ({ left: 0, top: 0, width: 0, height: 0 });
        handOffVideo(hidden as unknown as HTMLVideoElement, 6);
        expect(body.children).toHaveLength(0);
    });
});

describe('Reproducir todo', () => {
    it('en orden empieza por la primera; en aleatorio por una de la carpeta; vacía no hace nada', () => {
        expect(startPlayback([5, 6, 7], false)).toBe(5);
        expect(takeAutoplay(5)).toBe(true); // empezará sola al abrir el mezclador
        expect(startPlayback([5, 6, 7], true, () => 0.7)).toBe(7);
        expect(startPlayback([], true)).toBeNull();
    });
});
