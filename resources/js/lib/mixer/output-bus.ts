/**
 * Salida de audio COMPARTIDA por todas las canciones (reproducción continua).
 *
 *   canción A: pistas → fundido A ─┐
 *                                   ├→ volumen general → limitador → altavoces
 *   canción B: pistas → fundido B ─┘
 *
 * Un solo AudioContext para toda la app: así dos canciones pueden sonar a la
 * vez durante el crossfade, en el mismo reloj (sin huecos al encadenarlas), y
 * el limitador ve la SUMA de las dos.
 */

import { setLimiter } from '@/lib/mixer/limiter';

/** Lo que el bus necesita saber de cada canción conectada. */
export interface BusClient {
    /** ¿Está sonando? */
    readonly playing: boolean;
    /** ¿Alguna pista suya pasa de 0 dB (refuerzo)? */
    readonly boosted: boolean;
}

/**
 * ¿Debe actuar el limitador? Con alguna pista reforzada (como hasta ahora) o
 * con dos canciones sonando a la vez: en el crossfade la suma puede pasar de 0 dBFS.
 */
export function busNeedsLimiter(clients: Iterable<BusClient>): boolean {
    let playing = 0;
    for (const c of clients) {
        if (c.boosted) return true;
        if (c.playing) playing++;
    }
    return playing >= 2;
}

export class OutputBus {
    readonly ctx: AudioContext;
    /** Entrada del bus: aquí se conecta el fundido de cada canción. */
    readonly input: GainNode;
    private limiter: { compressor: DynamicsCompressorNode; makeupCompensation: GainNode };
    private clients = new Set<BusClient>();
    private limiting = false;

    constructor() {
        const Ctx = window.AudioContext || (window as unknown as { webkitAudioContext: typeof AudioContext }).webkitAudioContext;
        this.ctx = new Ctx();
        this.input = this.ctx.createGain();
        const compressor = this.ctx.createDynamicsCompressor();
        const makeupCompensation = this.ctx.createGain();
        this.limiter = { compressor, makeupCompensation };
        setLimiter(this.limiter, false);
        this.input.connect(compressor).connect(makeupCompensation).connect(this.ctx.destination);
    }

    setMaster(v: number): void {
        this.input.gain.setTargetAtTime(v, this.ctx.currentTime, 0.01);
    }

    add(client: BusClient): void {
        this.clients.add(client);
        this.refresh();
    }

    remove(client: BusClient): void {
        this.clients.delete(client);
        this.refresh();
        // Sin canciones abiertas (saliste del mezclador): el audio se suspende. play() lo reanuda.
        if (!this.clients.size) void this.ctx.suspend().catch(() => {});
    }

    /** Vuelve a decidir si el limitador actúa (llamar al cambiar mezcla, play o pausa). */
    refresh(): void {
        const on = busNeedsLimiter(this.clients);
        if (on !== this.limiting) {
            this.limiting = on;
            setLimiter(this.limiter, on);
        }
    }

    /** ¿Está actuando el limitador ahora? (para la interfaz y las pruebas) */
    get limiterOn(): boolean {
        return this.limiting;
    }
}

let bus: OutputBus | null = null;

/** El bus de la app (se crea la primera vez que se abre el mezclador). */
export function outputBus(): OutputBus {
    bus ??= new OutputBus();
    return bus;
}
