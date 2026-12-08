"""Volumen de las pistas: ganancia, sonoridad (LUFS) y limitador de pico real.

Solo usa numpy, scipy y soundfile (ya están en el entorno del separador).

    python volumen.py PISTA.wav [...] --salida CARPETA --lufs -14
    python volumen.py guitar_lead.wav guitar_rhythm.wav --salida CARPETA --gain-lead 6 --gain-rhythm 3
    python volumen.py PISTA.wav --gain PISTA=4.5 --salida CARPETA --pcm24
    python volumen.py PISTA.wav --medir

Medición (ITU-R BS.1770-5 / EBU Tech 3341):
  - Sonoridad: filtro K (dos biquads, coeficientes calculados para cualquier
    frecuencia de muestreo), bloques de 400 ms con 75 % de solape, compuerta
    absoluta de -70 LUFS y relativa de -10 LU. Pesos 1,0 (L, R, C) y 1,41 (Ls, Rs).
  - Pico real: sobremuestreo x4 (o más) con un FIR de fase lineal; nunca el pico de muestra.
    El techo del limitador se comprueba además con x16 cerca de los picos.

Limitador: anticipación de 5 ms sobre la envolvente de pico real (todos los
canales a la vez, para no mover la imagen estéreo), liberación exponencial de
100 ms y suavizado. La ganancia siempre baja ANTES del pico: no recorta la onda.
Al final se vuelve a medir el pico real y, si quedara por encima del techo por
redondeo, se baja la pista entera lo justo.
"""

from __future__ import annotations

import argparse
import json
import math
import sys
import time
from pathlib import Path

import numpy as np
from scipy import signal
from scipy.ndimage import minimum_filter1d, uniform_filter1d

PESOS_5_0 = (1.0, 1.0, 1.0, 1.41, 1.41)  # L, R, C, Ls, Rs (BS.1770; sin LFE)
BLOQUE_S, PASO_S = 0.4, 0.1
COMPUERTA_ABSOLUTA, COMPUERTA_RELATIVA = -70.0, -10.0
GANANCIA_MAXIMA_DB = 30.0


class Error(Exception):
    """Error con un mensaje para el usuario (en español)."""


# ------------------------------------------------------------------ sonoridad
def filtro_k(fs: float) -> np.ndarray:
    """Filtro K de BS.1770 como dos secciones de segundo orden (sos).

    Los parámetros analógicos (f0, G, Q) son los que reproducen exactamente los
    coeficientes publicados para 48 kHz; con ellos se obtiene el filtro para
    cualquier otra frecuencia (44,1 kHz incluida) por la transformada bilineal.
    """
    # Etapa 1: estante alto (+4 dB) que modela la cabeza.
    f0, g_db, q = 1681.974450955533, 3.999843853973347, 0.7071752369554196
    k = math.tan(math.pi * f0 / fs)
    vh = 10 ** (g_db / 20)
    vb = vh ** 0.4996667741545416
    a0 = 1 + k / q + k * k
    b1 = [(vh + vb * k / q + k * k) / a0, 2 * (k * k - vh) / a0, (vh - vb * k / q + k * k) / a0]
    a1 = [1.0, 2 * (k * k - 1) / a0, (1 - k / q + k * k) / a0]
    # Etapa 2: paso alto (RLB).
    f0, q = 38.13547087602444, 0.5003270373238773
    k = math.tan(math.pi * f0 / fs)
    a0 = 1 + k / q + k * k
    b2 = [1.0, -2.0, 1.0]
    a2 = [1.0, 2 * (k * k - 1) / a0, (1 - k / q + k * k) / a0]
    return np.array([b1 + a1, b2 + a2])


def _como_canales(x) -> np.ndarray:
    x = np.asarray(x, dtype=np.float64)
    return x[np.newaxis, :] if x.ndim == 1 else x


def _pesos(canales: int, pesos=None) -> np.ndarray:
    if pesos is not None:
        return np.asarray(pesos, dtype=np.float64)
    if canales <= 3:
        return np.ones(canales)
    if canales == 5:
        return np.array(PESOS_5_0)
    raise Error(f"Con {canales} canales hay que indicar los pesos de cada uno (BS.1770).")


def _energia_ponderada(x, fs: float, pesos=None) -> np.ndarray:
    """Suma de canales de la señal filtrada con K al cuadrado y con sus pesos, por muestra."""
    x = _como_canales(x)
    y = signal.sosfilt(filtro_k(fs), x, axis=-1)
    return np.einsum("c,cn->n", _pesos(x.shape[0], pesos), y * y)


def _lufs(energia_media):
    with np.errstate(divide="ignore"):
        return -0.691 + 10 * np.log10(energia_media)


def sonoridad_integrada(x, fs: float, pesos=None) -> float:
    """Sonoridad integrada (LUFS) con las compuertas de BS.1770. -inf si es silencio."""
    e = _energia_ponderada(x, fs, pesos)
    largo, paso = round(BLOQUE_S * fs), round(PASO_S * fs)
    if e.size < largo:
        return float("-inf")  # no hay ni un bloque completo
    acum = np.concatenate([[0.0], np.cumsum(e)])
    inicios = np.arange(0, e.size - largo + 1, paso)
    z = (acum[inicios + largo] - acum[inicios]) / largo  # energía media de cada bloque
    l = _lufs(z)
    z = z[l > COMPUERTA_ABSOLUTA]
    if z.size == 0:
        return float("-inf")
    umbral = _lufs(z.mean()) + COMPUERTA_RELATIVA
    z = z[_lufs(z) > umbral]
    return float(_lufs(z.mean()))


def sonoridad_maxima(x, fs: float, ventana_s: float, pesos=None) -> float:
    """Máximo de la sonoridad momentánea (0,4 s) o de corto plazo (3 s), sin compuerta,
    con la ventana deslizando muestra a muestra (medidor de archivos de Tech 3341)."""
    e = _energia_ponderada(x, fs, pesos)
    largo = round(ventana_s * fs)
    if e.size < largo:
        return float("-inf")
    acum = np.concatenate([[0.0], np.cumsum(e)])
    return float(_lufs(np.max(acum[largo:] - acum[:-largo]) / largo))


# ------------------------------------------------------------------ pico real
def _filtro_sobremuestreo(factor: int) -> np.ndarray:
    # Paso bajo en la Nyquist original; Kaiser con 48 coeficientes por fase:
    # rizado < 0,01 dB hasta 20 kHz a 44,1/48 kHz y > 90 dB de rechazo.
    return signal.firwin(48 * factor + 1, 1.0 / factor, window=("kaiser", 9.0))


def envolvente_pico(x, fs: float, factor: int = 4) -> np.ndarray:
    """Pico real (lineal) alrededor de cada muestra: el máximo de la señal
    sobremuestreada entre la muestra anterior y la siguiente, en todos los canales."""
    if factor < 4:
        raise Error("El pico real necesita sobremuestrear al menos x4.")
    x = _como_canales(x)
    n = x.shape[1]
    h = _filtro_sobremuestreo(factor)
    margen = len(h) // factor + 4
    bloque = 1 << 16
    env = np.zeros(n, dtype=np.float32)
    for canal in x:
        for s in range(0, n, bloque):
            e = min(n, s + bloque)
            a0, a1 = max(0, s - margen), min(n, e + margen)
            y = signal.resample_poly(canal[a0:a1], factor, 1, window=h)
            y = np.abs(y[(s - a0) * factor : (e - a0) * factor]).reshape(e - s, factor).max(axis=1)
            np.maximum(env[s:e], y, out=env[s:e])
    # lo que hay entre n-1 y n afecta a las dos muestras
    env[1:] = np.maximum(env[1:], env[:-1])
    return env


def pico_real_dbtp(x, fs: float, factor: int = 4) -> float:
    pico = float(envolvente_pico(x, fs, factor).max(initial=0.0))
    return 20 * math.log10(pico) if pico > 0 else float("-inf")


def pico_real_fino_dbtp(x, fs: float, factor: int = 4, fino: int = 16) -> float:
    """Pico real medido con x`fino` (por defecto x16) donde importa.

    Con x4 un pico entre muestras puede leerse hasta unas décimas de dB por debajo
    (BS.1770, anexo 2). Para no recalcular toda la pista con x16 (lento), se mide
    con x4 y se repite con x16 solo alrededor de las muestras que quedan a menos
    de 1 dB del máximo: lo que x4 no ve no puede estar más lejos.
    """
    x = _como_canales(x)
    env = envolvente_pico(x, fs, factor)
    maximo = float(env.max(initial=0.0))
    if maximo <= 0:
        return float("-inf")
    cerca = np.flatnonzero(env >= maximo * 10 ** (-1 / 20))
    margen = 64
    # agrupar las muestras cercanas en tramos (unidos si están a menos de 256 muestras)
    cortes = np.flatnonzero(np.diff(cerca) > 256)
    inicios = np.concatenate([[cerca[0]], cerca[cortes + 1]])
    finales = np.concatenate([cerca[cortes], [cerca[-1]]])
    pico = maximo
    for a, b in zip(inicios, finales):
        a0, b0 = max(0, a - margen), min(x.shape[1], b + margen + 1)
        pico = max(pico, float(envolvente_pico(x[:, a0:b0], fs, fino).max()))
    return 20 * math.log10(pico)


def pico_muestra_dbfs(x) -> float:
    pico = float(np.max(np.abs(x), initial=0.0))
    return 20 * math.log10(pico) if pico > 0 else float("-inf")


# ------------------------------------------------------------------ limitador
def _minimo_adelante(v: np.ndarray, largo: int) -> np.ndarray:
    """out[n] = min(v[n : n + largo + 1])"""
    tam = largo + 1
    return minimum_filter1d(v, size=tam, origin=-(tam // 2), mode="nearest")


def _media_atras(v: np.ndarray, largo: int) -> np.ndarray:
    """out[n] = media(v[n - largo : n + 1])"""
    tam = largo + 1
    return uniform_filter1d(v, size=tam, origin=(tam - 1) // 2, mode="nearest")


def limitar(x, fs: float, techo_dbtp: float = -1.0, anticipo_ms: float = 5.0,
            liberacion_ms: float = 100.0, factor: int = 4) -> tuple[np.ndarray, float]:
    """Limitador de pico real. Devuelve (audio, reducción máxima en dB)."""
    x = _como_canales(x)
    techo = 10 ** (techo_dbtp / 20)
    requerida = np.minimum(1.0, techo / np.maximum(envolvente_pico(x, fs, factor).astype(np.float64), 1e-12))
    if requerida.min() >= 1.0:
        return x, 0.0

    largo = max(2, round(anticipo_ms * fs / 1000))
    minimo = _minimo_adelante(requerida, largo)  # baja antes de que llegue el pico

    # Liberación exponencial sobre la atenuación d = -ln(g): d_rel[n] = max_k<=n d[k]·c^(n-k),
    # calculada sin bucles con un máximo acumulado en escala logarítmica.
    c = math.exp(-1.0 / (liberacion_ms / 1000 * fs))
    d = -np.log(minimo)
    idx = np.arange(d.size, dtype=np.float64)
    with np.errstate(divide="ignore"):
        t = np.log(d) - idx * math.log(c)
    d_rel = np.exp(np.maximum.accumulate(t) + idx * math.log(c))
    ganancia = _media_atras(np.exp(-d_rel), largo)  # rampas suaves; nunca por encima de lo requerido

    y = x * ganancia
    reduccion = -20 * math.log10(max(float(ganancia.min()), 1e-12))
    # Seguridad: el pico real final, medido con x16 cerca de los picos, no pasa del
    # techo (x4 puede leer algo bajo y la ganancia variable mueve los picos entre muestras).
    for _ in range(3):
        pico = pico_real_fino_dbtp(y, fs, factor)
        if pico <= techo_dbtp + 0.001:
            break
        ajuste = techo_dbtp - pico - 0.002
        y = y * 10 ** (ajuste / 20)
        reduccion -= ajuste
    return y, float(reduccion)


# ------------------------------------------------------------------ proceso
def procesar(x, fs: float, ganancia_db: float = 0.0, lufs: float | None = None,
             techo_dbtp: float = -1.0, factor: int = 4) -> tuple[np.ndarray, dict]:
    """Sube (o baja) el volumen y limita el pico real. Con lufs, primero normaliza a
    ese objetivo y ganancia_db se suma encima (p. ej. -14 LUFS y la solista +3 dB)."""
    x = _como_canales(x)
    antes = sonoridad_integrada(x, fs)
    informe = {
        "lufs_antes": _redondear(antes),
        "pico_real_antes_dbtp": _redondear(pico_real_dbtp(x, fs, factor)),
    }
    if lufs is None:
        objetivo = None
        g = ganancia_db
    else:
        if antes == float("-inf"):
            raise Error("La pista es silencio: no se puede normalizar su sonoridad.")
        objetivo = lufs + ganancia_db
        g = objetivo - antes
    if g > GANANCIA_MAXIMA_DB:
        raise Error(f"Haría falta subir {g:.1f} dB (máximo {GANANCIA_MAXIMA_DB:.0f}); la pista es casi silencio.")

    y, reduccion = limitar(x * 10 ** (g / 20), fs, techo_dbtp, factor=factor)
    if objetivo is not None:
        # El limitador quita algo de sonoridad: se corrige la ganancia hasta quedar a ±0,05 LU.
        for _ in range(4):
            err = objetivo - sonoridad_integrada(y, fs)
            if abs(err) < 0.05:
                break
            g = min(g + err, GANANCIA_MAXIMA_DB)
            y, reduccion = limitar(x * 10 ** (g / 20), fs, techo_dbtp, factor=factor)

    informe.update({
        "ganancia_db": round(g, 2),
        "objetivo_lufs": objetivo,
        "lufs_despues": _redondear(sonoridad_integrada(y, fs)),
        "pico_real_despues_dbtp": _redondear(pico_real_fino_dbtp(y, fs, factor)),
        "reduccion_limitador_db": round(reduccion, 2),
    })
    return y.astype(np.float32), informe


def _redondear(v: float):
    return None if v == float("-inf") else round(v, 2)


# ------------------------------------------------------------------ archivos
def leer(ruta: Path) -> tuple[np.ndarray, int]:
    import soundfile as sf

    if not ruta.is_file():
        raise Error(f"No se encuentra el archivo {ruta}.")
    try:
        datos, fs = sf.read(str(ruta), dtype="float32", always_2d=True)
    except Exception as e:  # noqa: BLE001 - se explica al usuario
        raise Error(f"No se pudo leer {ruta.name} (WAV, FLAC u OGG): {e}") from e
    return datos.T.copy(), fs


def guardar(ruta: Path, audio: np.ndarray, fs: int, pcm24: bool) -> None:
    import soundfile as sf

    ext = ruta.suffix.lower()
    formato = "FLAC" if ext == ".flac" else "WAV"
    entero = pcm24 or formato == "FLAC"
    sf.write(str(ruta), np.asarray(audio).T, fs, subtype="PCM_24" if entero else "FLOAT", format=formato)


def ganancias_por_pista(args) -> dict[str, float]:
    """--gain-lead / --gain-rhythm / --gain NOMBRE=DB -> {nombre de pista: dB}."""
    tabla = {}
    if getattr(args, "gain_lead", None) is not None:
        tabla["guitar_lead"] = args.gain_lead
    if getattr(args, "gain_rhythm", None) is not None:
        tabla["guitar_rhythm"] = args.gain_rhythm
    for par in getattr(args, "gain", None) or []:
        nombre, _, db = par.partition("=")
        try:
            tabla[nombre.strip()] = float(db)
        except ValueError:
            raise Error(f"--gain espera NOMBRE=DB (por ejemplo vocals=3), no «{par}».") from None
    return tabla


def agregar_opciones(p: argparse.ArgumentParser) -> None:
    """Opciones de volumen (las comparten volumen.py y guitarras.py)."""
    g = p.add_argument_group("volumen")
    g.add_argument("--gain-lead", type=float, metavar="DB", help="dB para la guitarra solista (guitar_lead)")
    g.add_argument("--gain-rhythm", type=float, metavar="DB", help="dB para la guitarra rítmica (guitar_rhythm)")
    g.add_argument("--gain", action="append", metavar="PISTA=DB",
                   help="dB para la pista con ese nombre de archivo, sin extensión (se puede repetir)")
    g.add_argument("--lufs", type=float, metavar="LUFS",
                   help="normalizar cada pista a esta sonoridad integrada (p. ej. -14); la ganancia se suma encima")
    g.add_argument("--techo", type=float, default=-1.0, metavar="DBTP",
                   help="pico real máximo tras el limitador (por defecto -1 dBTP)")
    g.add_argument("--sobremuestreo", type=int, default=4, choices=[4, 8, 16],
                   help="factor para medir el pico real (por defecto x4)")


def volumen_pedido(args) -> bool:
    return args.lufs is not None or bool(ganancias_por_pista(args))


def main() -> int:
    sys.stdout.reconfigure(encoding="utf-8", line_buffering=True)
    p = argparse.ArgumentParser(description="Ganancia, normalización LUFS y limitador de pico real.")
    p.add_argument("archivos", type=Path, nargs="+", help="pistas WAV o FLAC")
    p.add_argument("--salida", type=Path, help="carpeta para las pistas procesadas (no se sobrescriben las originales)")
    p.add_argument("--medir", action="store_true", help="solo medir (LUFS, pico real y pico de muestra)")
    p.add_argument("--pcm24", action="store_true", help="WAV de 24 bits en vez de float32")
    agregar_opciones(p)
    a = p.parse_args()

    tabla = ganancias_por_pista(a)
    if not a.medir:
        if not a.salida:
            raise Error("Indica --salida (o --medir para solo medir).")
        if not volumen_pedido(a):
            raise Error("No hay nada que hacer: usa --lufs, --gain-lead, --gain-rhythm o --gain PISTA=DB.")
        desconocidas = set(tabla) - {r.stem for r in a.archivos} - {"guitar_lead", "guitar_rhythm"}
        if desconocidas:
            raise Error(f"--gain para pistas que no están en la lista: {', '.join(sorted(desconocidas))}.")

    resultados = {}
    t0 = time.perf_counter()
    for ruta in a.archivos:
        x, fs = leer(ruta)
        if a.medir:
            info = {
                "lufs": _redondear(sonoridad_integrada(x, fs)),
                "lufs_momentanea_max": _redondear(sonoridad_maxima(x, fs, 0.4)),
                "lufs_corto_plazo_max": _redondear(sonoridad_maxima(x, fs, 3.0)),
                "pico_real_dbtp": _redondear(pico_real_dbtp(x, fs, a.sobremuestreo)),
                "pico_real_x16_dbtp": _redondear(pico_real_fino_dbtp(x, fs, a.sobremuestreo)),
                "pico_muestra_dbfs": _redondear(pico_muestra_dbfs(x)),
            }
            print(f"{ruta.name}: {info['lufs']} LUFS, pico real {info['pico_real_dbtp']} dBTP "
                  f"(pico de muestra {info['pico_muestra_dbfs']} dBFS)")
        else:
            if ruta.resolve().parent == a.salida.resolve():
                raise Error(f"La salida no puede ser la carpeta de {ruta.name}: no se sobrescriben las originales.")
            y, info = procesar(x, fs, tabla.get(ruta.stem, 0.0), a.lufs, a.techo, a.sobremuestreo)
            a.salida.mkdir(parents=True, exist_ok=True)
            destino = a.salida / ruta.name
            guardar(destino, y, fs, a.pcm24)
            info["archivo"] = str(destino)
            print(f"{ruta.name}: {info['lufs_antes']} -> {info['lufs_despues']} LUFS, "
                  f"ganancia {info['ganancia_db']:+.2f} dB, pico real {info['pico_real_despues_dbtp']} dBTP, "
                  f"limitador -{info['reduccion_limitador_db']:.2f} dB")
        resultados[ruta.name] = info
    print("RESULTADO " + json.dumps({"pistas": resultados, "segundos": round(time.perf_counter() - t0, 1)},
                                    ensure_ascii=False))
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except Error as e:
        print(f"Error: {e}", file=sys.stderr, flush=True)
        sys.exit(2)
