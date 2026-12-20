"""
Afinación y transposición de canciones para ACR Audio.

Se ejecuta con el Python del motor de acordes (tools/acordes/.venv: librosa,
soundfile, soxr y pyrubberband) y escribe por la salida estándar una línea
JSON por evento, igual que los demás motores:

  {"tipo":"progreso","pct":35}
  {"tipo":"afinacion","cents":12.3,"hz":443.1,"confianza":0.82,"en_440":false,...}
  {"tipo":"pista","pista":"vocals","semitonos":1.877,"motor":"rubberband"}
  {"tipo":"verificacion","cents":0.8,"hz":440.2,"ok":true}
  {"tipo":"fin"}
  {"tipo":"error","mensaje":"..."}        (y código de salida 1)

Uso:
  python afinacion.py detectar bass=ruta.flac other=ruta.flac ...
  python afinacion.py transponer --salida DIR --semitonos 2 --cents 12.3 --corregir
         --mover vocals,bass,other vocals=ruta.flac drums=ruta.flac ...
  python afinacion.py exportar --entrada DIR --zip archivo.zip --nombre "cancion_+2st_440"

Notas:
- La afinación se mide sobre las pistas con notas definidas (bajo, guitarras,
  piano, otros); nunca sobre la batería ni la voz (la voz desafina y desliza).
- La transposición y la corrección a 440 se aplican en UN solo paso por pista
  (semitonos − cents/100), para no degradar el audio con dos procesamientos.
- Todas las pistas salen con la misma cantidad de muestras que el original y
  la misma frecuencia de muestreo: quedan sincronizadas.
"""

import argparse
import json
import math
import os
import shutil
import sys
import warnings
import zipfile

warnings.filterwarnings("ignore")

AQUI = os.path.dirname(os.path.abspath(__file__))

SR_ANALISIS = 22050          # el mismo que el motor de acordes
EN_440 = 5.0                 # ± cents para considerar la canción "en 440"
VERIFICACION_OK = 3.0        # ± cents tras corregir
MAX_SEMITONOS = 12
AVISO_SEMITONOS = 4          # más allá, la calidad baja notablemente (sobre todo en voces)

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


def nombre_version(semitonos, corregir):
    """'+2st_440', '-3st', '0st_440'."""
    s = f"{int(semitonos):+d}st" if semitonos else "0st"
    return s + ("_440" if corregir else "")


def desplazamiento_total(semitonos, cents, corregir):
    """Semitonos pedidos + corrección de afinación (−cents/100), en un solo valor."""
    if not -MAX_SEMITONOS <= semitonos <= MAX_SEMITONOS:
        raise ValueError(f"El cambio de tono debe estar entre −{MAX_SEMITONOS} y +{MAX_SEMITONOS} semitonos.")
    return float(semitonos) - (float(cents) / 100.0 if corregir and cents is not None else 0.0)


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


# ---------------------------------------------------------- transposición

class _SoundfileFloat:
    """pyrubberband guarda sus archivos temporales en WAV de 16 bits; así van en float de 32."""

    @staticmethod
    def write(ruta, datos, sr):
        import soundfile as sf
        sf.write(ruta, datos, sr, subtype="FLOAT")

    @staticmethod
    def read(*args, **kwargs):
        import soundfile as sf
        return sf.read(*args, **kwargs)


def binario_rubberband():
    """rubberband de tools/afinacion/bin, RUBBERBAND_BIN o el del sistema (None si no hay)."""
    candidatos = [os.environ.get("RUBBERBAND_BIN") or "",
                  os.path.join(AQUI, "bin", "rubberband.exe"),
                  os.path.join(AQUI, "bin", "rubberband")]
    for c in candidatos:
        if c and os.path.isfile(c):
            return c
    return shutil.which("rubberband")


def pitch_shift(datos, sr, semitonos, voz=False, motor=None):
    """
    Cambia la altura sin cambiar el tempo. `datos`: (muestras, canales).
    Con rubberband: motor R3 (--fine) y, en la voz, conservando formantes.
    Respaldo: librosa.effects.pitch_shift con 1200 divisiones por octava.
    Devuelve (audio, motor usado) con la misma cantidad de muestras.
    """
    import numpy as np

    n = datos.shape[0]
    if abs(semitonos) < 1e-4:
        return datos, "sin cambio"

    rb = motor if motor is not None else binario_rubberband()
    if rb:
        import pyrubberband.pyrb as pyrb
        pyrb.__dict__["__RUBBERBAND_UTIL"] = rb
        pyrb.sf = _SoundfileFloat
        opciones = {"--fine": ""}
        if voz:
            opciones["--formant"] = ""
        salida = pyrb.pitch_shift(datos, sr, semitonos, rbargs=opciones)
        usado = "rubberband"
    else:
        import librosa
        canales = [librosa.effects.pitch_shift(datos[:, c], sr=sr, n_steps=semitonos * 100,
                                               bins_per_octave=1200, res_type="soxr_hq")
                   for c in range(datos.shape[1])]
        salida = np.stack(canales, axis=1)
        usado = "librosa"

    salida = np.asarray(salida, dtype=np.float32)
    if salida.ndim == 1:
        salida = salida[:, None]
    # Misma longitud exacta que el original (rubberband puede variar unas muestras).
    if salida.shape[0] < n:
        salida = np.pad(salida, ((0, n - salida.shape[0]), (0, 0)))
    return salida[:n], usado


def transpose_song(pistas, salida, semitonos=0, fix_tuning=True, cents=0.0,
                   stems=None, shift_drums=False, al_avanzar=None, al_latir=None):
    """
    Transpone y/o corrige la afinación de todas las pistas en un solo paso.

    `pistas`: dict nombre -> ruta. `stems`: pistas a transponer (None = todas
    menos la batería, salvo shift_drums). Las demás se copian tal cual.
    Escribe {salida}/{pista}.flac (24 bits) y mezcla.flac, con la misma
    cantidad de muestras y frecuencia que el original.
    Devuelve dict con el desplazamiento aplicado y el detalle por pista.
    """
    import numpy as np
    import soundfile as sf

    total = desplazamiento_total(semitonos, cents, fix_tuning)
    elegidas = set(stems) if stems is not None else {p for p in pistas if p not in NO_TONALES}
    if shift_drums:
        elegidas |= {p for p in pistas if p in NO_TONALES}
    else:
        elegidas -= set(NO_TONALES)

    os.makedirs(salida, exist_ok=True)
    nombres = list(pistas)
    # Todas con la longitud y la frecuencia de la primera.
    info = sf.info(pistas[nombres[0]])
    sr_ref, largo = info.samplerate, info.frames
    rb = binario_rubberband()

    def procesar(nombre):
        datos, sr = leer(pistas[nombre])
        if sr != sr_ref:
            import soxr
            datos = soxr.resample(datos, sr, sr_ref, quality="VHQ").astype("float32")
        if datos.shape[0] < largo:
            datos = np.pad(datos, ((0, largo - datos.shape[0]), (0, 0)))
        datos = datos[:largo]
        mover = nombre in elegidas
        if mover:
            datos, motor = pitch_shift(datos, sr_ref, total, voz=(nombre == "vocals"), motor=rb or "")
        else:
            motor = "sin cambio"
        sf.write(os.path.join(salida, f"{nombre}.flac"), np.clip(datos, -1, 1), sr_ref, subtype="PCM_24")
        return {"semitonos": round(total, 3) if mover else 0.0, "motor": motor}

    # rubberband usa un solo núcleo por proceso: las pistas van en paralelo.
    from concurrent.futures import FIRST_COMPLETED, ThreadPoolExecutor, wait
    detalle = {}
    hilos = max(1, min(len(nombres), (os.cpu_count() or 2) - 1, 8))
    with ThreadPoolExecutor(max_workers=hilos) as pool:
        tareas = {pool.submit(procesar, n): n for n in nombres}
        pendientes = set(tareas)
        while pendientes:
            hechas, pendientes = wait(pendientes, timeout=5, return_when=FIRST_COMPLETED)
            if not hechas and al_latir:
                al_latir()  # sigue trabajando: que no se dé por colgado
            for tarea in hechas:
                nombre = tareas[tarea]
                detalle[nombre] = tarea.result()
                if al_avanzar:
                    al_avanzar(nombre, detalle[nombre], len(detalle) / len(nombres))

    # Mezcla de comprobación (y para exportar): todas menos el original.
    partes = [n for n in nombres if n != "original"] or nombres
    mezcla = np.zeros((largo, 2), dtype=np.float32)
    for nombre in partes:
        datos, _ = leer(os.path.join(salida, f"{nombre}.flac"))
        mezcla += datos[:, :2] if datos.shape[1] >= 2 else np.repeat(datos, 2, axis=1)
    pico = float(np.max(np.abs(mezcla))) if mezcla.size else 0.0
    if pico > 1.0:
        mezcla = mezcla / pico * 0.98
    sf.write(os.path.join(salida, "mezcla.flac"), mezcla, sr_ref, subtype="PCM_24")

    return {"semitonos_total": round(total, 4), "muestras": largo, "sr": sr_ref,
            "pistas": detalle, "elegidas": sorted(elegidas)}


def exportar(entrada, zip_destino, nombre):
    """ZIP con la mezcla y cada pista en WAV de 24 bits: {nombre}.wav y {nombre}_{pista}.wav."""
    import soundfile as sf
    archivos = sorted(f for f in os.listdir(entrada) if f.endswith(".flac"))
    tmp = zip_destino + ".tmp"
    with zipfile.ZipFile(tmp, "w", compression=zipfile.ZIP_STORED, allowZip64=True) as z:
        for f in archivos:
            pista = f[:-5]
            datos, sr = sf.read(os.path.join(entrada, f), dtype="float32", always_2d=True)
            wav = os.path.join(os.path.dirname(zip_destino), f"_{pista}.wav")
            sf.write(wav, datos, sr, subtype="PCM_24")
            destino = f"{nombre}.wav" if pista == "mezcla" else f"{nombre}_{pista}.wav"
            z.write(wav, destino)
            os.unlink(wav)
    os.replace(tmp, zip_destino)
    return len(archivos)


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
    ap = argparse.ArgumentParser(description="Afinación y transposición (ACR Audio)")
    sub = ap.add_subparsers(dest="accion", required=True)

    d = sub.add_parser("detectar")
    d.add_argument("pistas", nargs="+", help="nombre=ruta")

    t = sub.add_parser("transponer")
    t.add_argument("pistas", nargs="+", help="nombre=ruta")
    t.add_argument("--salida", required=True)
    t.add_argument("--semitonos", type=int, default=0)
    t.add_argument("--cents", type=float, default=0.0, help="Afinación detectada")
    t.add_argument("--corregir", action="store_true", help="Corregir a 440")
    t.add_argument("--mover", default="", help="Pistas a transponer, separadas por comas")

    e = sub.add_parser("exportar")
    e.add_argument("--entrada", required=True)
    e.add_argument("--zip", required=True)
    e.add_argument("--nombre", required=True)

    args = ap.parse_args()
    emitir(tipo="progreso", pct=1)

    if args.accion == "detectar":
        pistas = _pares(args.pistas)
        r = detect_tuning(pistas)
        emitir(tipo="progreso", pct=100)
        emitir(tipo="afinacion", **r)

    elif args.accion == "transponer":
        pistas = _pares(args.pistas)
        mover = [p for p in args.mover.split(",") if p] if args.mover else None
        emitir(tipo="motor", rubberband=bool(binario_rubberband()))

        def avance(nombre, det, frac):
            emitir(tipo="pista", pista=nombre, **det)
            emitir(tipo="progreso", pct=int(5 + frac * 85))

        r = transpose_song(pistas, args.salida, args.semitonos, args.corregir, args.cents,
                           stems=mover, shift_drums=bool(mover and "drums" in mover),
                           al_avanzar=avance, al_latir=lambda: emitir(tipo="latido"))
        emitir(tipo="resultado", semitonos_total=r["semitonos_total"], muestras=r["muestras"], sr=r["sr"])

        # Verificación: se vuelve a medir sobre las pistas transpuestas.
        movidas = {p: os.path.join(args.salida, f"{p}.flac") for p in r["elegidas"]
                   if p in PISTAS_AFINACION}
        if args.corregir and movidas:
            try:
                v = detect_tuning(movidas)
                emitir(tipo="verificacion", cents=v["cents"], hz=v["hz"],
                       ok=abs(v["cents"]) <= VERIFICACION_OK)
            except ValueError:
                pass
        emitir(tipo="progreso", pct=100)

    else:
        n = exportar(args.entrada, args.zip, args.nombre)
        emitir(tipo="exportado", archivos=n)

    emitir(tipo="fin")


if __name__ == "__main__":
    try:
        main()
    except Exception as exc:  # noqa: BLE001 - se informa a Laravel
        emitir(tipo="error", mensaje=f"{type(exc).__name__}: {exc}")
        sys.exit(1)
