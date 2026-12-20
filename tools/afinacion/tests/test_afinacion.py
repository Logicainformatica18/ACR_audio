"""Detección de la afinación con tonos sintéticos.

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

    def test_446_corregido_queda_en_440(self):
        # "Corregir a 440" baja la canción los cents detectados: el resultado debe medir ±3 cents.
        d = af.detect_tuning({"bass": self.guardar("bass", linea(446.0))})
        corregida = 446.0 * 2 ** (-d["cents"] / 1200)
        v = af.detect_tuning({"bass": self.guardar("bass2", linea(corregida))})
        self.assertLessEqual(abs(v["cents"]), 3.0)

    def test_la_bateria_no_se_usa(self):
        ruido = (np.random.default_rng(1).standard_normal(SR * 20) * 0.3).astype(np.float32)
        r = af.detect_tuning({"drums": self.guardar("drums", ruido),
                              "bass": self.guardar("bass", linea(440.0))})
        self.assertLessEqual(abs(r["cents"]), af.EN_440)



if __name__ == "__main__":
    unittest.main()
