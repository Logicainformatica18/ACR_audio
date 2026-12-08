/**
 * Crossfade de VIDEO entre canciones (reproducción continua).
 *
 * Al cambiar de canción con crossfade, el <video> de la que termina no se
 * destruye: se saca de la página (es un elemento creado a mano, no por React),
 * se deja flotando en el mismo sitio y se desvanece durante el crossfade. La
 * página de la siguiente lo coloca encima de su propio video y termina el
 * fundido: se ve un fundido encadenado de un video al otro, igual que el audio.
 */

interface Ghost {
    wrap: HTMLDivElement;
    el: HTMLVideoElement;
    /** performance.now() en que termina el fundido. */
    until: number;
    timer: number;
}

let ghost: Ghost | null = null;

/** ¿Este <video> es el que se está despidiendo? (entonces su página no lo destruye) */
export function isGhost(el: HTMLVideoElement): boolean {
    return ghost?.el === el;
}

/** Suelta el video que se despedía (al terminar el fundido o si ya no hace falta). */
export function dropGhost(): void {
    if (!ghost) return;
    const g = ghost;
    ghost = null;
    window.clearTimeout(g.timer);
    g.el.pause();
    g.el.removeAttribute('src');
    g.el.load();
    g.wrap.remove();
}

/**
 * La canción que termina deja su video flotando donde estaba y lo desvanece en
 * `seconds` (lo que dura el crossfade). Con 0 s no hay fundido: corte directo.
 */
export function handOffVideo(el: HTMLVideoElement | null, seconds: number): void {
    dropGhost();
    if (!el || !el.isConnected || seconds <= 0.05 || el.readyState < 2) return;
    const r = el.getBoundingClientRect();
    if (!r.width || !r.height) return; // oculto: nada que fundir
    const wrap = document.createElement('div');
    wrap.setAttribute('aria-hidden', 'true');
    Object.assign(wrap.style, {
        position: 'fixed',
        left: `${r.left}px`,
        top: `${r.top}px`,
        width: `${r.width}px`,
        height: `${r.height}px`,
        zIndex: '40',
        pointerEvents: 'none',
        opacity: '1',
        background: 'transparent',
        transition: `opacity ${seconds}s linear`,
    });
    Object.assign(el.style, { width: '100%', height: '100%', maxHeight: 'none', objectFit: 'contain' });
    wrap.appendChild(el); // sale de la página de la canción que termina
    document.body.appendChild(wrap);
    void wrap.offsetWidth; // que el navegador vea la opacidad 1 antes de bajarla
    wrap.style.opacity = '0';
    const ms = seconds * 1000;
    ghost = { wrap, el, until: performance.now() + ms, timer: window.setTimeout(dropGhost, ms + 300) };
}

/**
 * La página de la siguiente canción pone el video que se despide encima del
 * suyo (dentro de `box`, que debe tener position: relative) y termina el fundido.
 */
export function adoptGhost(box: HTMLElement): void {
    const g = ghost;
    if (!g) return;
    const left = g.until - performance.now();
    if (left <= 50) {
        dropGhost();
        return;
    }
    const opacity = getComputedStyle(g.wrap).opacity;
    g.wrap.style.transition = 'none';
    Object.assign(g.wrap.style, { position: 'absolute', left: '0', top: '0', width: '100%', height: '100%', opacity });
    box.appendChild(g.wrap);
    void g.wrap.offsetWidth;
    g.wrap.style.transition = `opacity ${left / 1000}s linear`;
    g.wrap.style.opacity = '0';
}
