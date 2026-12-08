"""Separa la guitarra en SOLISTA (lead) y RÍTMICA (rhythm).

Se ejecuta con el Python del separador (el mismo entorno que audio-separator):

    python guitarras.py CANCION.mp3 --salida CARPETA
    python guitarras.py CANCION.mp3 --salida CARPETA --guitarra htdemucs --pista-guitarra stems/guitar.flac
    python guitarras.py CANCION.mp3 --salida CARPETA --modo paneo

Pasos:
  1. Guitarras de la mezcla:
       becruily (por defecto)  Mel-Band Roformer Guitar de becruily sobre la mezcla original.
       htdemucs (rápido)       la pista de guitarra que ya generó htdemucs_6s (--pista-guitarra).
  2. Solista / rítmica:
       modelo (por defecto)    Mel-Band Roformer Lead/Rhythm Guitar de listra92 sobre las guitarras.
                               Saca la solista; la rítmica es guitarras - solista.
       paneo                   mid/side: el centro es la solista y los lados la rítmica
                               (para canciones con las rítmicas abiertas a los lados).

Salida: guitar_lead.wav y guitar_rhythm.wav (WAV float32; --pcm24 para 24 bits; --formato FLAC).
Con --guardar-guitarra también guitar.wav (todas las guitarras del paso 1).

Volumen (opcional, ver volumen.py): --gain-lead 6 --gain-rhythm 3, --lufs -14,
--techo -1 (pico real máximo). Tras subir la ganancia siempre actúa el limitador.

Los modelos usan la clase MelBandRoformer de audio-separator 0.48.0 (fijado en
requirements.txt) con una inferencia por chunks igual a la de
Music-Source-Separation-Training (ZFTurbo), con la que se entrenaron. Ver
docs/DECISIONES.md (G1-G6).
"""

from __future__ import annotations

import argparse
import hashlib
import inspect
import json
import os
import sys
import time
import urllib.request
from pathlib import Path

# Salida en UTF-8 y sin búfer: Laravel lee el progreso en vivo.
sys.stdout.reconfigure(encoding="utf-8", line_buffering=True)
sys.stderr.reconfigure(encoding="utf-8", line_buffering=True)

SAMPLE_RATE = 44100

# Archivos de cada modelo, de dónde se descargan y su SHA-256 (el que publica Hugging Face).
MODELOS = {
    "becruily": {
        "nombre": "Mel-Band Roformer Guitar (becruily)",
        "ckpt": "becruily_guitar.ckpt",
        "yaml": "config_guitar_becruily.yaml",
        "url": "https://huggingface.co/becruily/mel-band-roformer-guitar/resolve/main/",
        "sha256": "83472bbf125774af5282d2e0b86df89eaf2dd45e8a4ec8d68e820ebf3e42a83c",
        "mb": 45,
    },
    "listra92": {
        "nombre": "Mel-Band Roformer Lead/Rhythm Guitar (listra92)",
        "ckpt": "model_mel_band_roformer_ep_72_sdr_3.2232.ckpt",
        "yaml": "config_mel_band_roformer_Lead_Rhythm_Guitar.yaml",
        "url": "https://huggingface.co/listra92/MyModels/resolve/main/misc/",
        "sha256": "b3c47bca33609ca1ba0bb2d2076410bfd1eb941b051b72afc1f3e24d12b17eef",
        "mb": 337,
    },
}


class Error(Exception):
    """Error con un mensaje para el usuario (en español)."""


def log(msg: str) -> None:
    print(msg, flush=True)


# ------------------------------------------------------------------ progreso
class Progreso:
    """Imprime "NN%|" (como las barras de tqdm) para que Laravel muestre el avance.

    Cada etapa ocupa una parte del total; el porcentaje solo avanza.
    """

    def __init__(self, etapas: dict[str, float]):
        total = sum(etapas.values())
        self.inicio, acumulado = {}, 0.0
        for nombre, peso in etapas.items():
            self.inicio[nombre] = (acumulado / total, peso / total)
            acumulado += peso
        self.ultimo = -1

    def __call__(self, etapa: str, fraccion: float) -> None:
        base, ancho = self.inicio[etapa]
        pct = int(100 * (base + ancho * min(max(fraccion, 0.0), 1.0)))
        if pct > self.ultimo:
            self.ultimo = pct
            log(f"Progreso: {pct:3d}%|")


# ------------------------------------------------------------------ modelos
def asegurar_modelo(clave: str, carpeta: Path, descargar: bool) -> tuple[Path, Path]:
    info = MODELOS[clave]
    ckpt, yaml_ = carpeta / info["ckpt"], carpeta / info["yaml"]
    faltan = [p for p in (ckpt, yaml_) if not p.is_file()]
    if not faltan:
        return ckpt, yaml_
    if not descargar:
        nombres = ", ".join(p.name for p in faltan)
        raise Error(
            f"Falta el modelo {info['nombre']} ({nombres}) en {carpeta}. "
            f"Descárgalo de {info['url']} o deja que se descargue solo (GUITARS_MODELS_DIR dentro del proyecto)."
        )
    carpeta.mkdir(parents=True, exist_ok=True)
    for destino in faltan:
        url = info["url"] + destino.name
        tam = f" (unos {info['mb']} MB)" if destino == ckpt else ""
        log(f"Descargando {destino.name}{tam} de {url}")
        temporal = destino.with_suffix(destino.suffix + ".part")
        with urllib.request.urlopen(url, timeout=60) as r, open(temporal, "wb") as f:
            while bloque := r.read(1 << 20):
                f.write(bloque)
        if destino == ckpt:
            h = hashlib.sha256()
            with open(temporal, "rb") as f:
                while bloque := f.read(1 << 20):
                    h.update(bloque)
            if h.hexdigest() != info["sha256"]:
                temporal.unlink(missing_ok=True)
                raise Error(f"El archivo descargado {destino.name} no coincide con el publicado (SHA-256). Vuelve a intentarlo.")
        os.replace(temporal, destino)
    return ckpt, yaml_


def cargar_modelo(clave: str, carpeta: Path, descargar: bool, device):
    """Crea el MelBandRoformer de audio-separator con los parámetros del .yaml y carga sus pesos.

    audio-separator 0.48.0 no pasa mlp_expansion_factor al MaskEstimator (usa
    siempre 4); MSST sí. Sin respetarlo, 300 de los 636 pesos de estos modelos no
    encajan. Aquí se respeta durante la construcción y los pesos se cargan en
    modo estricto: si algo no cuadra, falla en vez de separar mal.
    """
    import torch
    import yaml

    ckpt, ruta_yaml = asegurar_modelo(clave, carpeta, descargar)
    with open(ruta_yaml, encoding="utf-8") as f:
        cfg = yaml.load(f, Loader=yaml.FullLoader)
    modelo = construir_modelo(cfg)

    pesos = torch.load(ckpt, map_location="cpu", weights_only=True)
    if isinstance(pesos, dict) and "state_dict" in pesos:
        pesos = pesos["state_dict"]
    try:
        modelo.load_state_dict(pesos, strict=True)
    except RuntimeError as e:
        raise Error(
            f"El modelo {MODELOS[clave]['nombre']} no encaja con la implementación de audio-separator instalada "
            f"(¿otra versión que 0.48.0?): {str(e)[:300]}"
        ) from e
    return modelo.to(device).eval(), cfg


def construir_modelo(cfg: dict):
    """MelBandRoformer de audio-separator con los parámetros del .yaml (pesos sin cargar).

    El parche es temporal y solo afecta a este proceso: audio-separator no se
    modifica en disco. Si una versión futura ya pasa mlp_expansion_factor, el
    valor del .yaml sigue mandando (no se pasa dos veces).
    """
    try:
        import audio_separator.separator.uvr_lib_v5.roformer.mel_band_roformer as mbr
    except ImportError as e:
        raise Error(
            "Esta versión de audio-separator no trae MelBandRoformer donde se esperaba "
            f"(probado con 0.48.0, la de requirements.txt): {e}"
        ) from e

    aceptados = set(inspect.signature(mbr.MelBandRoformer.__init__).parameters) - {"self"}
    args = {k: v for k, v in cfg["model"].items() if k in aceptados}
    mlp = cfg["model"].get("mlp_expansion_factor", 4)

    original = mbr.MaskEstimator
    mbr.MaskEstimator = lambda **kw: original(**{**kw, "mlp_expansion_factor": mlp})
    try:
        return mbr.MelBandRoformer(**args)
    except TypeError as e:
        raise Error(
            "La versión instalada de audio-separator cambió MelBandRoformer o MaskEstimator "
            f"(probado con 0.48.0, la de requirements.txt): {e}"
        ) from e
    finally:
        mbr.MaskEstimator = original


def separar(modelo, cfg, audio, device, fp16: bool, solapes: int, lote: int, avance) -> "np.ndarray":
    """Inferencia por chunks con solapamiento y fundido, como demix de MSST.

    audio: (canales, muestras) float32. Devuelve la pista objetivo con la misma forma.
    """
    import numpy as np
    import torch

    C = int(cfg["audio"]["chunk_size"])
    paso = max(1, C // solapes)
    fundido = C // 10
    borde = C - paso
    n = audio.shape[1]

    mezcla = torch.from_numpy(audio)
    relleno = borde if (n > 2 * borde and borde > 0) else 0
    if relleno:
        mezcla = torch.nn.functional.pad(mezcla.unsqueeze(0), (relleno, relleno), mode="reflect").squeeze(0)
    total = mezcla.shape[1]

    ventana_base = torch.ones(C)
    if fundido:
        ventana_base[:fundido] = torch.linspace(0, 1, fundido)
        ventana_base[-fundido:] = torch.linspace(1, 0, fundido)

    resultado = torch.zeros_like(mezcla)
    cuenta = torch.zeros(total)
    usar_fp16 = fp16 and device.type == "cuda"
    inicios = list(range(0, total, paso))

    def trozo(i):
        parte = mezcla[:, i : i + C]
        largo = parte.shape[1]
        if largo < C:
            modo = "reflect" if largo > C // 2 + 1 else "constant"
            parte = torch.nn.functional.pad(parte.unsqueeze(0), (0, C - largo), mode=modo).squeeze(0)
        return parte, largo

    with torch.inference_mode():
        # Varios chunks a la vez (lote) aprovechan mejor la GPU; el resultado es el mismo.
        for k in range(0, len(inicios), lote):
            grupo = inicios[k : k + lote]
            partes = [trozo(i) for i in grupo]
            x = torch.stack([p for p, _ in partes]).to(device)
            with torch.autocast(device_type=device.type, dtype=torch.float16, enabled=usar_fp16):
                y = modelo(x)
            y = y.float().reshape(len(grupo), -1, C).cpu()  # (lote, canales, C) en modelos de una pista

            for j, (i, (_, largo)) in enumerate(zip(grupo, partes)):
                ventana = ventana_base.clone()
                if i == 0 and fundido:
                    ventana[:fundido] = 1
                if i + C >= total and fundido:
                    ventana[-fundido:] = 1
                resultado[:, i : i + largo] += y[j, :, :largo] * ventana[:largo]
                cuenta[i : i + largo] += ventana[:largo]
            avance(min(k + lote, len(inicios)) / len(inicios))

    salida = resultado / cuenta.clamp_min(1e-8)
    if relleno:
        salida = salida[:, relleno:-relleno]
    return salida.numpy().astype(np.float32)


# ------------------------------------------------------------------ audio
def leer_audio(ruta: Path):
    """Lee cualquier formato (wav, flac, mp3, m4a, ogg) a 44,1 kHz estéreo float32."""
    import librosa
    import numpy as np

    if not ruta.is_file():
        raise Error(f"No se encuentra el archivo {ruta}.")
    try:
        audio, _ = librosa.load(str(ruta), sr=SAMPLE_RATE, mono=False)
    except Exception as e:  # noqa: BLE001 - se explica al usuario
        raise Error(f"No se pudo leer {ruta.name}: {e}") from e
    if audio.ndim == 1:
        audio = np.stack([audio, audio])
    elif audio.shape[0] > 2:
        audio = audio[:2]
    return np.ascontiguousarray(audio, dtype=np.float32)


def guardar(ruta: Path, audio, formato: str, pcm24: bool) -> None:
    """WAV float32 (sin pérdida ni recorte), o 24 bits. Nunca se recorta: si un
    formato entero se pasaría de 0 dBFS, se baja el volumen de esa pista."""
    import numpy as np
    import soundfile as sf

    entero = formato == "FLAC" or pcm24
    pico = float(np.max(np.abs(audio))) if audio.size else 0.0
    if entero and pico > 0.999:
        audio = audio * (0.999 / pico)
        log(f"  {ruta.name}: el pico ({pico:.2f}) pasaba de 0 dBFS; se bajó {20 * np.log10(pico / 0.999):.1f} dB para no recortar.")
    subtipo = "PCM_24" if entero else "FLOAT"
    sf.write(str(ruta), audio.T, SAMPLE_RATE, subtype=subtipo, format=formato)


# ------------------------------------------------------------------ principal
def main() -> int:
    p = argparse.ArgumentParser(description="Separa la guitarra en solista (lead) y rítmica (rhythm).")
    p.add_argument("entrada", type=Path, help="canción (mezcla original)")
    p.add_argument("--salida", type=Path, required=True, help="carpeta donde se guardan las pistas")
    p.add_argument("--guitarra", choices=["becruily", "htdemucs"], default="becruily",
                   help="de dónde salen las guitarras: becruily (mejor, por defecto) o htdemucs (rápido, reutiliza su pista)")
    p.add_argument("--pista-guitarra", type=Path, help="pista de guitarra de htdemucs_6s (obligatoria con --guitarra htdemucs)")
    p.add_argument("--modo", choices=["modelo", "paneo"], default="modelo",
                   help="cómo se separan solista y rítmica: modelo (listra92, por defecto) o paneo (mid/side)")
    p.add_argument("--modelos", type=Path, default=Path(__file__).resolve().parent / "modelos",
                   help="carpeta de los modelos (por defecto tools/separador/modelos)")
    p.add_argument("--sin-descargar", action="store_true", help="no descargar un modelo que falte")
    p.add_argument("--formato", choices=["WAV", "FLAC"], default="WAV")
    p.add_argument("--pcm24", action="store_true", help="WAV de 24 bits en vez de float32")
    p.add_argument("--solapes", type=int, default=4, help="ventanas solapadas por chunk (más = algo mejor y más lento; 4 por defecto)")
    p.add_argument("--lote", type=int, default=4,
                   help="chunks que se procesan a la vez en la GPU (4 por defecto, unos 2 GB de VRAM; con poca VRAM usa 1)")
    p.add_argument("--sin-fp16", action="store_true", help="calcular en float32 (más VRAM y más lento)")
    p.add_argument("--cpu", action="store_true", help="usar el procesador aunque haya GPU")
    p.add_argument("--guardar-guitarra", action="store_true", help="guardar también guitar.wav (todas las guitarras)")
    import volumen

    volumen.agregar_opciones(p)  # --gain-lead, --gain-rhythm, --gain PISTA=DB, --lufs, --techo
    a = p.parse_args()
    try:
        ganancias = volumen.ganancias_por_pista(a)
    except volumen.Error as e:
        raise Error(str(e)) from e

    if a.guitarra == "htdemucs" and not a.pista_guitarra:
        raise Error("Con --guitarra htdemucs hay que indicar --pista-guitarra (la guitarra que generó htdemucs_6s).")
    if a.solapes < 1 or a.lote < 1:
        raise Error("--solapes y --lote deben ser 1 o más.")

    import torch

    device = torch.device("cuda" if torch.cuda.is_available() and not a.cpu else "cpu")
    nombre_device = torch.cuda.get_device_name(0) if device.type == "cuda" else "procesador"
    fp16 = not a.sin_fp16 and device.type == "cuda"
    log(f"Dispositivo: {device.type} ({nombre_device}){' con fp16' if fp16 else ''} · torch {torch.__version__}")

    etapas = {}
    if a.guitarra == "becruily":
        etapas["guitarras"] = 1.0
    if a.modo == "modelo":
        etapas["solista"] = 1.4  # modelo más grande y chunks más cortos
    etapas["guardar"] = 0.1
    progreso = Progreso(etapas)
    tiempos: dict[str, float] = {}
    t0 = time.perf_counter()

    # 1. Guitarras
    if a.guitarra == "becruily":
        mezcla = leer_audio(a.entrada)
        log(f"Paso 1: guitarras con {MODELOS['becruily']['nombre']} ({mezcla.shape[1] / SAMPLE_RATE:.0f} s de audio)")
        t = time.perf_counter()
        modelo, cfg = cargar_modelo("becruily", a.modelos, not a.sin_descargar, device)
        guitarras = separar(modelo, cfg, mezcla, device, fp16, a.solapes, a.lote, lambda f: progreso("guitarras", f))
        del modelo, mezcla
        if device.type == "cuda":
            torch.cuda.empty_cache()
        tiempos["guitarras"] = round(time.perf_counter() - t, 1)
    else:
        log(f"Paso 1: guitarras de htdemucs_6s ({a.pista_guitarra.name})")
        guitarras = leer_audio(a.pista_guitarra)

    # 2. Solista / rítmica
    t = time.perf_counter()
    if a.modo == "modelo":
        log(f"Paso 2: solista y rítmica con {MODELOS['listra92']['nombre']}")
        modelo, cfg = cargar_modelo("listra92", a.modelos, not a.sin_descargar, device)
        solista = separar(modelo, cfg, guitarras, device, fp16, a.solapes, a.lote, lambda f: progreso("solista", f))
        ritmica = guitarras - solista
        del modelo
    else:
        log("Paso 2: solista y rítmica por paneo (centro = solista, lados = rítmica)")
        medio = (guitarras[0] + guitarras[1]) / 2
        lados = (guitarras[0] - guitarras[1]) / 2
        import numpy as np

        solista = np.stack([medio, medio])
        ritmica = np.stack([lados, -lados])
    tiempos["solista_ritmica"] = round(time.perf_counter() - t, 1)
    if device.type == "cuda":
        tiempos["vram_max_gb"] = round(torch.cuda.max_memory_allocated() / 2**30, 2)

    # 3. Guardar
    a.salida.mkdir(parents=True, exist_ok=True)
    ext = "wav" if a.formato == "WAV" else "flac"
    archivos = {"guitar_lead": solista, "guitar_rhythm": ritmica}
    if a.guardar_guitarra:
        archivos["guitar"] = guitarras
    # 3b. Volumen (opcional): ganancia y/o LUFS, y limitador de pico real.
    informe_volumen = {}
    if volumen.volumen_pedido(a):
        t = time.perf_counter()
        for nombre in list(archivos):
            if nombre not in ganancias and a.lufs is None:
                continue  # sin cambios para esta pista
            try:
                archivos[nombre], info = volumen.procesar(
                    archivos[nombre], SAMPLE_RATE, ganancias.get(nombre, 0.0), a.lufs, a.techo, a.sobremuestreo)
            except volumen.Error as e:
                raise Error(f"{nombre}: {e}") from e
            informe_volumen[nombre] = info
            log(f"  Volumen {nombre}: {info['lufs_antes']} -> {info['lufs_despues']} LUFS, "
                f"{info['ganancia_db']:+.2f} dB, pico real {info['pico_real_despues_dbtp']} dBTP "
                f"(limitador -{info['reduccion_limitador_db']:.2f} dB)")
        tiempos["volumen"] = round(time.perf_counter() - t, 1)

    salida = {}
    for nombre, audio in archivos.items():
        ruta = a.salida / f"{nombre}.{ext}"
        guardar(ruta, audio, a.formato, a.pcm24)
        salida[nombre] = str(ruta)
    progreso("guardar", 1.0)

    tiempos["total"] = round(time.perf_counter() - t0, 1)
    log(f"Listo en {tiempos['total']} s: " + ", ".join(Path(r).name for r in salida.values()))
    log("RESULTADO " + json.dumps({
        "archivos": salida, "device": device.type, "gpu": nombre_device, "fp16": fp16,
        "torch": torch.__version__,
        "guitarra": a.guitarra, "modo": a.modo, "segundos": tiempos,
        **({"volumen": informe_volumen} if informe_volumen else {}),
    }, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except Error as e:
        print(f"Error: {e}", file=sys.stderr, flush=True)
        sys.exit(2)
    except KeyboardInterrupt:
        sys.exit(130)
