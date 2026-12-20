"""
Detección de la afinación de referencia (A4) para ACR Audio.

Se ejecuta con el Python del motor de acordes (tools/acordes/.venv: librosa,
soundfile y soxr) y escribe por la salida estándar una línea JSON por evento,
igual que los demás motores:

  {"tipo":"progreso","pct":35}
  {"tipo":"afinacion","cents":12.3,"hz":443.1,"confianza":0.82,"en_440":false,...}
  {"tipo":"fin"}
  {"tipo":"error","mensaje":"..."}        (y código de salida 1)

Uso:
  python afinacion.py detectar bass=ruta.flac other=ruta.flac ...

La afinación se mide sobre las pistas con notas definidas (bajo, guitarras,
piano, otros); nunca sobre la batería ni la voz (la voz desafina y desliza).
El cambio de tono se hace en el navegador, en tiempo real (SoundTouch): el
mezclador usa los cents detectados para "Corregir a 440".
"""

import argparse
import json
import math
import os
import sys
import warnings

warnings.filterwarnings("ignore")

SR_ANALISIS = 22050          # el mismo que el motor de acordes
EN_440 = 5.0                 # ± cents para considerar la canción "en 440"

# Pistas que se usan para medir la afinación (ni batería ni voz).
PISTAS_AFINACION = ("bass", "guitar", "guitar_rhythm", "guitar_lead", "piano", "other",
                    "instrumental", "original")
# Pistas monofónicas o casi: pyin es fiable en ellas.
PISTAS_PYIN = ("bass", "guitar_lead", "guitar", "other", "piano", "instrumental", "original")
NO_TONALES = ("drums",)

# pyin: notas estables
PYIN_FRAGMENTOS = 3          # fragmentos con más energía por pista
PYIN_FRAGMENTO_S = 15.0
PYIN_MIN_NOTA_S = 0.15       # notas más cortas se ignoran
PYIN_MAX_VARIACION = 20.0    # cents de variación máxima dentro de una nota estable
PYIN_MIN_NOTAS = 8


def emitir(**evento):
    sys.stdout.write(json.dumps(evento, ensure_ascii=False) + "\n")
    sys.stdout.flush()


def hz_de(cents):
    """Frecuencia de referencia del La4 para una desviación en cents."""
    return 440.0 * 2 ** (cents / 1200.0)


# ------------------------------------------------------------------ carga

def leer(ruta):
    """Audio en float32 con forma (muestras, canales) y su frecuencia."""
    import soundfile as sf
    datos, sr = sf.read(ruta, dtype="float32", always_2d=True)
    return datos, sr


def a_mono(datos, sr, sr_destino=SR_ANALISIS):
    import soxr
    mono = datos.mean(axis=1)
    if sr != sr_destino:
        mono = soxr.resample(mono, sr, sr_destino)
    return mono.astype("float32")


def mezcla_mono(rutas, sr_destino=SR_ANALISIS):
    import numpy as np
    mezcla = None
    for ruta in rutas:
        datos, sr = leer(ruta)
        mono = a_mono(datos, sr, sr_destino)
        if mezcla is None:
            mezcla = mono
        else:
            n = max(len(mezcla), len(mono))
            mezcla = np.pad(mezcla, (0, n - len(mezcla))) + np.pad(mono, (0, n - len(mono)))
    if mezcla is None:
        return np.zeros(0, dtype="float32")
    pico = float(np.max(np.abs(mezcla))) if len(mezcla) else 0.0
    return (mezcla / pico * 0.9).astype("float32") if pico > 0 else mezcla


# ------------------------------------------------------------- detección

def _media_circular(desvios, pesos=None):
    """Media de desviaciones en cents que "dan la vuelta" en ±50 y su concentración (0-1)."""
    import numpy as np
    d = np.asarray(desvios, dtype=float)
    w = np.ones_like(d) if pesos is None else np.asarray(pesos, dtype=float)
    ang = d / 100.0 * 2 * np.pi
    c, s = np.sum(w * np.cos(ang)), np.sum(w * np.sin(ang))
    total = np.sum(w)
    if total <= 0:
        return 0.0, 0.0
    media = math.atan2(s, c) / (2 * math.pi) * 100.0
    return float(media), float(math.hypot(c, s) / total)


def _fragmentos(y, sr, n, largo_s):
    """Los n fragmentos de largo_s segundos con más energía (para no analizar silencios)."""
    import numpy as np
    largo = int(largo_s * sr)
    if len(y) <= largo * n:
        return [y]
    paso = largo
    energias = [(float(np.mean(y[i:i + largo] ** 2)), i) for i in range(0, len(y) - largo, paso)]
    energias.sort(reverse=True)
    elegidos = sorted(i for _, i in energias[:n])
    return [y[i:i + largo] for i in elegidos]


def notas_estables_pyin(y, sr, fmin, fmax):
    """
    Desviación (cents respecto al semitono más cercano en A440) de cada nota
    estable que encuentra pyin: tramos con voz de al menos PYIN_MIN_NOTA_S
    segundos cuya altura no varía más de PYIN_MAX_VARIACION cents.
    Devuelve listas (desvíos, duraciones).
    """
    import librosa
    import numpy as np

    hop = 256
    desvios, duraciones = [], []
    for trozo in _fragmentos(y, sr, PYIN_FRAGMENTOS, PYIN_FRAGMENTO_S):
        if len(trozo) < sr:
            continue
        f0, voz, prob = librosa.pyin(trozo, fmin=fmin, fmax=fmax, sr=sr,
                                     frame_length=2048, hop_length=hop,
                                     resolution=0.02)
        midi = np.full(len(f0), np.nan)
        ok = voz & np.isfinite(f0) & (prob > 0.5)
        midi[ok] = librosa.hz_to_midi(f0[ok])

        # Cortar en notas: un cambio de semitono o un cuadro sin voz cierra la nota.
        inicio = None
        min_cuadros = int(PYIN_MIN_NOTA_S * sr / hop)
        for i in range(len(midi) + 1):
            valido = i < len(midi) and not np.isnan(midi[i])
            mismo = valido and inicio is not None and round(midi[i]) == round(midi[inicio])
            if inicio is not None and not mismo:
                tramo = midi[inicio:i]
                if len(tramo) >= min_cuadros:
                    cents = (tramo - np.round(tramo)) * 100.0
                    if np.ptp(cents) <= PYIN_MAX_VARIACION:
                        desvios.append(float(np.median(cents)))
                        duraciones.append(len(tramo) * hop / sr)
                inicio = None
            if valido and inicio is None:
                inicio = i
    return desvios, duraciones


def detect_tuning(pistas, sr=SR_ANALISIS):
    """
    Afinación de referencia de una canción.

    `pistas`: dict nombre -> ruta (pistas separadas) o una sola ruta (mezcla).
    Usa librosa.estimate_tuning sobre la mezcla de las pistas tonales y, como
    validación cruzada, pyin sobre notas estables del bajo y las demás.

    Devuelve dict: cents, hz, confianza (0-1), en_440, cents_estimate,
    cents_pyin, notas (cuántas notas estables validaron).
    """
    import librosa
    import numpy as np

    if isinstance(pistas, str):
        pistas = {"original": pistas}
    tonales = {k: v for k, v in pistas.items() if k in PISTAS_AFINACION}
    if not tonales:
        tonales = {k: v for k, v in pistas.items() if k not in NO_TONALES and k != "vocals"} or dict(pistas)

    y = mezcla_mono(list(tonales.values()), sr)
    if len(y) < sr or float(np.max(np.abs(y))) < 1e-4:
        raise ValueError("El audio está vacío o es demasiado corto para medir la afinación.")

    # 1) Estimación global (resolución de 1 cent).
    bins = librosa.estimate_tuning(y=y, sr=sr, resolution=0.01, bins_per_octave=12)
    cents_est = float(bins) * 100.0

    # 2) Validación con pyin en notas estables.
    desvios, duraciones = [], []
    for nombre in PISTAS_PYIN:
        if nombre not in tonales:
            continue
        datos, sr_i = leer(tonales[nombre])
        mono = a_mono(datos, sr_i, sr)
        # fmin en una nota exacta de A440: la rejilla de pyin (cada 2 cents) parte de fmin.
        fmin, fmax = (hz_de(0) * 2 ** ((26 - 69) / 12), 400.0) if nombre == "bass" else (hz_de(0) * 2 ** ((37 - 69) / 12), 1400.0)
        d, w = notas_estables_pyin(mono, sr, fmin, fmax)
        desvios += d
        duraciones += w
        if len(desvios) >= 200:
            break

    cents_pyin, concentracion = (None, 0.0)
    if len(desvios) >= PYIN_MIN_NOTAS:
        cents_pyin, concentracion = _media_circular(desvios, duraciones)

    # 3) Combinar y estimar la confianza.
    if cents_pyin is None:
        cents = cents_est
        confianza = 0.4
    else:
        diferencia = abs((cents_est - cents_pyin + 50) % 100 - 50)
        acuerdo = max(0.0, 1.0 - diferencia / 25.0)
        if diferencia <= 10:
            # pyin (notas estables, rejilla de 2 cents) es más preciso: pesa el triple.
            cents, _ = _media_circular([cents_est, cents_pyin], [1, 3])
        else:
            # No coinciden: manda pyin si sus notas están muy concentradas.
            cents = cents_pyin if concentracion >= 0.8 else cents_est
        cantidad = min(1.0, len(desvios) / 40.0)
        confianza = 0.25 + 0.75 * acuerdo * (0.5 * concentracion + 0.5 * cantidad)

    cents = round(float(cents), 1)
    return {
        "cents": cents,
        "hz": round(hz_de(cents), 2),
        "confianza": round(float(min(1.0, max(0.0, confianza))), 2),
        "en_440": abs(cents) <= EN_440,
        "cents_estimate": round(cents_est, 1),
        "cents_pyin": None if cents_pyin is None else round(cents_pyin, 1),
        "notas": len(desvios),
    }


# -------------------------------------------------------------------- CLI

def _pares(lista):
    """['bass=C:/x.flac', ...] -> {'bass': 'C:/x.flac'} (respetando la unidad C:)."""
    pistas = {}
    for item in lista:
        nombre, sep, ruta = item.partition("=")
        if not sep or not nombre or not ruta:
            raise ValueError(f"Pista mal indicada: {item} (usa nombre=ruta)")
        if not os.path.isfile(ruta):
            raise FileNotFoundError(f"No existe la pista: {ruta}")
        pistas[nombre] = ruta
    return pistas


def main():
    ap = argparse.ArgumentParser(description="Afinación de referencia (ACR Audio)")
    sub = ap.add_subparsers(dest="accion", required=True)
    d = sub.add_parser("detectar")
    d.add_argument("pistas", nargs="+", help="nombre=ruta")
    args = ap.parse_args()

    emitir(tipo="progreso", pct=1)
    r = detect_tuning(_pares(args.pistas))
    emitir(tipo="progreso", pct=100)
    emitir(tipo="afinacion", **r)
    emitir(tipo="fin")


if __name__ == "__main__":
    try:
        main()
    except Exception as exc:  # noqa: BLE001 - se informa a Laravel
        emitir(tipo="error", mensaje=f"{type(exc).__name__}: {exc}")
        sys.exit(1)
