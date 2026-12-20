"""Detección de afinación y transposición con tonos sintéticos.

    tools\\acordes\\.venv\\Scripts\\python.exe -m unittest discover -s tools/afinacion/tests -v

Los tonos tienen armónicos y notas que cambian (como un bajo real) para que
pyin y estimate_tuning trabajen igual que con música.
"""

from __future__ import annotations

import os
import sys
import tempfile
import unittest
from pathlib import Path

import numpy as np
import soundfile as sf

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import afinacion as af  # noqa: E402

SR = 44100


def nota(f, segundos, sr=SR):
    """Nota con 4 armónicos y envolvente suave (ataque/caída de 20 ms)."""
    t = np.arange(int(segundos * sr)) / sr
    y = sum((0.6 / k) * np.sin(2 * np.pi * f * k * t) for k in range(1, 5))
    env = np.minimum(1, np.minimum(t, t[::-1]) / 0.02)
    return (y * env * 0.5).astype(np.float32)


def linea(referencia=440.0, segundos=24, sr=SR):
    """Línea de bajo/guitarra: La, Do, Re, Mi, Sol... afinada respecto a `referencia`."""
    midis = [45, 48, 50, 52, 55, 57, 52, 50]
    partes = []
    i = 0
    while sum(len(p) for p in partes) < segundos * sr:
        m = midis[i % len(midis)]
        partes.append(nota(referencia * 2 ** ((m - 69) / 12), 0.75, sr))
        i += 1
    return np.concatenate(partes)[: segundos * sr]


def frecuencia(y, sr=SR):
    """Frecuencia fundamental dominante por FFT con interpolación parabólica."""
    y = y[len(y) // 4: -len(y) // 4] if len(y) > sr else y
    w = np.hanning(len(y))
    espectro = np.abs(np.fft.rfft(y * w))
    k = int(np.argmax(espectro))
    a, b, c = np.log(espectro[k - 1: k + 2] + 1e-12)
    delta = 0.5 * (a - c) / (a - 2 * b + c)
    return (k + delta) * sr / len(y)


class Base(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.mkdtemp(prefix="afin_")

    def tearDown(self):
        import shutil
        shutil.rmtree(self.dir, ignore_errors=True)

    def guardar(self, nombre, y, sr=SR, canales=2):
        ruta = os.path.join(self.dir, f"{nombre}.flac")
        datos = np.stack([y] * canales, axis=1) if canales > 1 else y
        sf.write(ruta, datos, sr, subtype="PCM_24")
        return ruta


class Deteccion(Base):
    def test_440_esta_en_440(self):
        r = af.detect_tuning({"bass": self.guardar("bass", linea(440.0))})
        self.assertLessEqual(abs(r["cents"]), af.EN_440)
        self.assertTrue(r["en_440"])
        self.assertAlmostEqual(r["hz"], 440.0, delta=1.3)
        self.assertGreater(r["confianza"], 0.5)

    def test_446_se_detecta(self):
        esperado = 1200 * np.log2(446 / 440)  # ≈ 23,5 cents
        r = af.detect_tuning({"bass": self.guardar("bass", linea(446.0))})
        self.assertAlmostEqual(r["cents"], esperado, delta=3)
        self.assertAlmostEqual(r["hz"], 446.0, delta=1.0)
        self.assertFalse(r["en_440"])
        self.assertGreater(r["cents_pyin"], 15)

    def test_446_se_corrige_a_440(self):
        pistas = {"bass": self.guardar("bass", linea(446.0)),
                  "other": self.guardar("other", linea(446.0) * 0.5)}
        d = af.detect_tuning(pistas)
        salida = os.path.join(self.dir, "out")
        af.transpose_song(pistas, salida, 0, True, d["cents"])
        v = af.detect_tuning({"bass": os.path.join(salida, "bass.flac")})
        self.assertLessEqual(abs(v["cents"]), af.VERIFICACION_OK)

    def test_la_bateria_no_se_usa(self):
        ruido = (np.random.default_rng(1).standard_normal(SR * 20) * 0.3).astype(np.float32)
        r = af.detect_tuning({"drums": self.guardar("drums", ruido),
                              "bass": self.guardar("bass", linea(440.0))})
        self.assertLessEqual(abs(r["cents"]), af.EN_440)


class Transposicion(Base):
    def test_la_mas_3_semitonos_es_do(self):
        la = nota(440.0, 3.0)
        salida, motor = af.pitch_shift(la[:, None], SR, 3)
        self.assertEqual(salida.shape[0], len(la))  # misma duración, en muestras
        self.assertAlmostEqual(frecuencia(salida[:, 0]), 523.25, delta=1.5)
        self.assertIn(motor, ("rubberband", "librosa"))

    def test_respaldo_librosa(self):
        la = nota(440.0, 2.0)
        salida, motor = af.pitch_shift(la[:, None], SR, 3, motor="")
        self.assertEqual(motor, "librosa")
        self.assertEqual(salida.shape[0], len(la))
        self.assertAlmostEqual(frecuencia(salida[:, 0]), 523.25, delta=2.0)

    def test_todas_las_pistas_misma_longitud(self):
        pistas = {
            "vocals": self.guardar("vocals", nota(440.0, 5.0)),
            "drums": self.guardar("drums", nota(100.0, 4.7)),     # más corta
            "bass": self.guardar("bass", nota(110.0, 5.0)),
            "other": self.guardar("other", nota(330.0, 5.0, 48000), sr=48000),  # otra frecuencia
        }
        salida = os.path.join(self.dir, "out")
        r = af.transpose_song(pistas, salida, 2, True, 12.0)
        self.assertAlmostEqual(r["semitonos_total"], 1.88, places=3)
        self.assertNotIn("drums", r["elegidas"])
        largos = set()
        for nombre in [*pistas, "mezcla"]:
            info = sf.info(os.path.join(salida, f"{nombre}.flac"))
            self.assertEqual(info.samplerate, SR)
            largos.add(info.frames)
        self.assertEqual(largos, {5 * SR})

    def test_bateria_sin_cambio_por_defecto(self):
        y = nota(200.0, 2.0)
        pistas = {"drums": self.guardar("drums", y), "bass": self.guardar("bass", nota(110.0, 2.0))}
        salida = os.path.join(self.dir, "out")
        r = af.transpose_song(pistas, salida, 5, False, 0.0)
        self.assertEqual(r["pistas"]["drums"]["semitonos"], 0.0)
        datos, _ = sf.read(os.path.join(salida, "drums.flac"), always_2d=True)
        self.assertLess(np.max(np.abs(datos[:, 0] - y)), 1e-4)
        r = af.transpose_song(pistas, salida, 5, False, 0.0, shift_drums=True)
        self.assertEqual(r["pistas"]["drums"]["semitonos"], 5.0)

    def test_elegir_pistas(self):
        pistas = {"vocals": self.guardar("vocals", nota(440.0, 1.0)),
                  "bass": self.guardar("bass", nota(110.0, 1.0))}
        r = af.transpose_song(pistas, os.path.join(self.dir, "o"), -2, False, 0.0, stems=["bass"])
        self.assertEqual(r["pistas"]["vocals"]["semitonos"], 0.0)
        self.assertEqual(r["pistas"]["bass"]["semitonos"], -2.0)

    def test_rango(self):
        with self.assertRaises(ValueError):
            af.desplazamiento_total(13, 0, False)
        self.assertEqual(af.desplazamiento_total(-12, 0, False), -12.0)
        self.assertAlmostEqual(af.desplazamiento_total(2, 12.3, True), 1.877)
        self.assertEqual(af.desplazamiento_total(2, 12.3, False), 2.0)

    def test_nombre_version(self):
        self.assertEqual(af.nombre_version(2, True), "+2st_440")
        self.assertEqual(af.nombre_version(-3, False), "-3st")
        self.assertEqual(af.nombre_version(0, True), "0st_440")

    def test_exportar_zip_wav(self):
        import zipfile
        pistas = {"bass": self.guardar("bass", nota(110.0, 1.0)),
                  "vocals": self.guardar("vocals", nota(440.0, 1.0))}
        salida = os.path.join(self.dir, "out")
        af.transpose_song(pistas, salida, 2, True, 0.0)
        destino = os.path.join(self.dir, "x.zip")
        af.exportar(salida, destino, "cancion_+2st_440")
        with zipfile.ZipFile(destino) as z:
            nombres = sorted(z.namelist())
        self.assertEqual(nombres, ["cancion_+2st_440.wav", "cancion_+2st_440_bass.wav",
                                   "cancion_+2st_440_vocals.wav"])


if __name__ == "__main__":
    unittest.main()
