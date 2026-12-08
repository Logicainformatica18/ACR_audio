"""Medición de sonoridad y pico real contra EBU Tech 3341 (v4, 2023), y limitador.

    python -m unittest discover -s tools/separador/tests -v

Las señales de la tabla 1 de Tech 3341 se sintetizan aquí tal como las define
el documento (los casos 7 y 8 son grabaciones reales que no se pueden generar).
Si pyloudnorm está instalado, también se compara con él (±0,1 LU).
"""

from __future__ import annotations

import math
import sys
import unittest
from pathlib import Path

import numpy as np
from scipy import signal

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import volumen as v  # noqa: E402

FS = 48000  # frecuencia de las señales oficiales de Tech 3341
TOL_LU = 0.1


def tonos(segmentos, fs=FS, canales=2, f=1000.0):
    """Seno de f Hz en fase en todos los canales; segmentos = [(segundos, dBFS o None=silencio)]."""
    partes = []
    for dur, db in segmentos:
        n = round(dur * fs)
        amp = 0.0 if db is None else 10 ** (db / 20)
        partes.append(np.full(n, amp))
    amp = np.concatenate(partes)
    t = np.arange(amp.size) / fs
    s = amp * np.sin(2 * np.pi * f * t)
    return np.tile(s, (canales, 1))


def seno_tp(fs, frac, amplitud, fase_grados, dur=1.0):
    """Casos 15-19: seno a fs/frac con fundido de 10 ms al inicio y al final."""
    n = round(dur * fs)
    t = np.arange(n)
    s = amplitud * np.sin(2 * np.pi * t / frac + math.radians(fase_grados))
    fundido = round(0.01 * fs)
    rampa = np.linspace(0, 1, fundido)
    s[:fundido] *= rampa
    s[-fundido:] *= rampa[::-1]
    return np.tile(s, (2, 1))


def caso_20(desfase: int, fs=FS):
    """Casos 20-23: seno fs/6 (0,5) con un solo periodo de fs/4 (1,0) continuo en fase,
    sintetizado a 4·fs, filtrado y diezmado con 0-3 muestras de desfase."""
    alto = 4 * fs
    per6, per4 = alto // (fs // 6), alto // (fs // 4)  # muestras por periodo a 4·fs: 24 y 16
    antes = np.arange(per6 * 400)  # 200 ms de fs/6, terminando en fase 0
    a = 0.5 * np.sin(2 * np.pi * antes / per6)
    b = 1.0 * np.sin(2 * np.pi * np.arange(per4) / per4)
    c = 0.5 * np.sin(2 * np.pi * np.arange(per6 * 400) / per6)
    s = np.concatenate([a, b, c])
    fundido = round(0.005 * alto)
    rampa = np.linspace(0, 1, fundido)
    s[:fundido] *= rampa
    s[-fundido:] *= rampa[::-1]
    h = signal.firwin(1201, 0.95 / 4, window=("kaiser", 10.0))  # anti-aliasing por debajo de fs/2
    s = np.convolve(s, h, mode="same")
    return np.tile(s[desfase::4], (2, 1))


class FiltroK(unittest.TestCase):
    def test_coeficientes_48k_iguales_a_bs1770(self):
        sos = v.filtro_k(48000)
        np.testing.assert_allclose(sos[0], [1.53512485958697, -2.69169618940638, 1.19839281085285,
                                            1.0, -1.69065929318241, 0.73248077421585], atol=1e-10)
        np.testing.assert_allclose(sos[1], [1.0, -2.0, 1.0, 1.0, -1.99004745483398, 0.99007225036621], atol=1e-10)


class SonoridadTech3341(unittest.TestCase):
    """Casos 1-6 (integrada), 9-13 (corto plazo y momentánea), a 48 kHz y a 44,1 kHz."""

    resultados: list = []

    def medir(self, nombre, valor, esperado, tol=TOL_LU):
        type(self).resultados.append((nombre, esperado, valor))
        self.assertAlmostEqual(valor, esperado, delta=tol, msg=nombre)

    def test_casos_integrada(self):
        casos = {
            1: [(20, -23.0)],
            2: [(20, -33.0)],
            3: [(10, -36.0), (60, -23.0), (10, -36.0)],
            4: [(10, -72.0), (10, -36.0), (60, -23.0), (10, -36.0), (10, -72.0)],
            5: [(20, -26.0), (20.1, -20.0), (20, -26.0)],
        }
        for fs in (48000, 44100):
            for num, seg in casos.items():
                esperado = -33.0 if num == 2 else -23.0
                self.medir(f"Caso {num} I ({fs} Hz)", v.sonoridad_integrada(tonos(seg, fs), fs), esperado)

    def test_caso_6_cinco_canales(self):
        x = np.vstack([tonos([(20, db)], canales=1) for db in (-28.0, -28.0, -24.0, -30.0, -30.0)])
        self.medir("Caso 6 I (5.0)", v.sonoridad_integrada(x, FS), -23.0)

    def test_caso_1_momentanea_y_corto_plazo(self):
        x = tonos([(20, -23.0)])
        self.medir("Caso 1 M máx", v.sonoridad_maxima(x, FS, 0.4), -23.0)
        self.medir("Caso 1 S máx", v.sonoridad_maxima(x, FS, 3.0), -23.0)

    def test_caso_9_corto_plazo_constante(self):
        x = tonos([(1.34, -20.0), (1.66, -30.0)] * 5)
        s = self.serie(x, 3.0)
        self.medir("Caso 9 S mín (tras 3 s)", float(s.min()), -23.0)
        self.medir("Caso 9 S máx (tras 3 s)", float(s.max()), -23.0)

    def test_caso_10_corto_plazo_maximo_por_segmento(self):
        peor = max((abs(v.sonoridad_maxima(tonos([(i * 0.15, None), (3, -23.0), (1, None)]), FS, 3.0) + 23.0), i)
                   for i in range(20))
        self.medir(f"Caso 10 S máx (peor de 20, i={peor[1]})", -23.0 + peor[0], -23.0)

    def test_caso_12_momentanea_constante(self):
        x = tonos([(0.18, -20.0), (0.22, -30.0)] * 25)
        m = self.serie(x, 0.4)[round(0.6 * FS):]  # «constante después de 1 s»
        self.medir("Caso 12 M mín (tras 1 s)", float(m.min()), -23.0)
        self.medir("Caso 12 M máx (tras 1 s)", float(m.max()), -23.0)

    def test_caso_13_momentanea_maxima_por_segmento(self):
        peor = max((abs(v.sonoridad_maxima(tonos([(i * 0.02, None), (0.4, -23.0), (1, None)]), FS, 0.4) + 23.0), i)
                   for i in range(20))
        self.medir(f"Caso 13 M máx (peor de 20, i={peor[1]})", -23.0 + peor[0], -23.0)

    def test_calibracion_18_dbfs(self):
        self.medir("Calibración 1 kHz -18 dBFS", v.sonoridad_integrada(tonos([(20, -18.0)]), FS), -18.0)

    def test_silencio_es_menos_infinito(self):
        self.assertEqual(v.sonoridad_integrada(np.zeros((2, FS * 2)), FS), float("-inf"))

    @staticmethod
    def serie(x, ventana):
        """Sonoridad sin compuerta con la ventana terminando en cada muestra (desde que se llena)."""
        e = v._energia_ponderada(x, FS)
        largo = round(ventana * FS)
        acum = np.concatenate([[0.0], np.cumsum(e)])
        return v._lufs((acum[largo:] - acum[:-largo]) / largo)


class PicoRealTech3341(unittest.TestCase):
    """Casos 15-23: tolerancia de Tech 3341 = +0,2 / -0,4 dB."""

    resultados: list = []

    def medir(self, nombre, x, esperado):
        valor = v.pico_real_dbtp(x, FS, 4)
        type(self).resultados.append((nombre, esperado, valor, v.pico_muestra_dbfs(x)))
        self.assertLessEqual(valor, esperado + 0.2, nombre)
        self.assertGreaterEqual(valor, esperado - 0.4, nombre)

    def test_casos_15_a_19(self):
        self.medir("Caso 15 (fs/4, 0°)", seno_tp(FS, 4, 0.50, 0.0), -6.0)
        self.medir("Caso 16 (fs/4, 45°)", seno_tp(FS, 4, 0.50, 45.0), -6.0)
        self.medir("Caso 17 (fs/6, 60°)", seno_tp(FS, 6, 0.50, 60.0), -6.0)
        self.medir("Caso 18 (fs/8, 67,5°)", seno_tp(FS, 8, 0.50, 67.5), -6.0)
        self.medir("Caso 19 (fs/4, 45°, 1,41)", seno_tp(FS, 4, 1.41, 45.0), 3.0)

    def test_casos_20_a_23(self):
        for desfase in range(4):
            self.medir(f"Caso {20 + desfase} (desfase {desfase})", caso_20(desfase), 0.0)

    def test_pico_real_no_es_pico_de_muestra(self):
        x = seno_tp(FS, 4, 0.50, 45.0)  # las muestras caen a 0,354; el pico real es 0,5
        self.assertLess(v.pico_muestra_dbfs(x), -8.9)
        self.assertGreater(v.pico_real_dbtp(x, FS), -6.4)

    def test_sobremuestreo_minimo_x4(self):
        with self.assertRaises(v.Error):
            v.envolvente_pico(np.zeros((2, 100)), FS, 2)


class Limitador(unittest.TestCase):
    def musica(self, fs=44100, dur=8.0, semilla=1):
        """Ruido rosado con golpes y un seno: picos y sonoridad parecidos a una pista real."""
        rng = np.random.default_rng(semilla)
        n = round(dur * fs)
        blanco = rng.standard_normal((2, n))
        b, a = [0.049922035, -0.095993537, 0.050612699, -0.004408786], [1, -2.494956002, 2.017265875, -0.522189400]
        rosa = signal.lfilter(b, a, blanco, axis=-1)
        golpes = np.zeros(n)
        golpes[:: fs // 2] = 1.0
        golpes = signal.lfilter([1.0], [1.0, -0.9995], golpes) * np.sin(2 * np.pi * 60 * np.arange(n) / fs)
        x = 0.1 * rosa / np.std(rosa) + 0.5 * golpes + 0.05 * np.sin(2 * np.pi * 440 * np.arange(n) / fs)
        return x / np.max(np.abs(x)) * 0.7

    def test_subir_12_db_no_pasa_de_menos_1_dbtp(self):
        fs = 44100
        y, red = v.limitar(self.musica(fs) * 10 ** (12 / 20), fs, -1.0)
        self.assertLessEqual(v.pico_real_dbtp(y, fs, 16), -1.0 + 0.001)
        self.assertGreater(red, 6.0)

    def test_pico_fino_igual_que_x16_en_toda_la_pista(self):
        """La medida x16 «solo cerca de los picos» da lo mismo que x16 en toda la señal."""
        fs = 44100
        x = self.musica(fs, semilla=4)
        x[:, ::7] *= -1.0  # mucho contenido agudo: x4 se queda corto entre muestras
        self.assertAlmostEqual(v.pico_real_fino_dbtp(x, fs), v.pico_real_dbtp(x, fs, 16), places=6)
        self.assertLessEqual(v.pico_real_dbtp(x, fs, 4), v.pico_real_dbtp(x, fs, 16))

    def test_sin_recorte_bruto_en_un_seno(self):
        """Un seno de 1 kHz subido 12 dB: el limitador baja la ganancia sin deformar la onda
        (un recorte a lo bruto daría armónicos impares a -20 dB o más)."""
        fs = 48000
        x = tonos([(3, -3.0)], fs)
        y, _ = v.limitar(x * 10 ** (12 / 20), fs, -1.0)
        tramo = y[0, fs : 2 * fs] * signal.windows.blackmanharris(fs)
        espectro = np.abs(np.fft.rfft(tramo))
        fundamental = espectro[1000]
        armonicos = max(espectro[k * 1000] for k in range(2, 10))
        self.assertLess(20 * np.log10(armonicos / fundamental), -80)
        self.assertAlmostEqual(v.pico_real_dbtp(y[:, fs:2 * fs], fs, 16), -1.0, delta=0.05)

    def test_estereo_enlazado(self):
        """Los dos canales reciben la misma ganancia: la imagen estéreo no se mueve."""
        fs = 44100
        x = self.musica(fs)
        x[1] *= 0.5
        y, _ = v.limitar(x * 4, fs, -1.0)
        mascara = np.abs(x[1]) > 1e-3
        np.testing.assert_allclose(y[0][mascara] / x[0][mascara], y[1][mascara] / x[1][mascara], rtol=1e-6)

    def test_bajo_el_techo_no_cambia_nada(self):
        fs = 44100
        x = self.musica(fs) * 0.5
        y, red = v.limitar(x, fs, -1.0)
        self.assertEqual(red, 0.0)
        np.testing.assert_array_equal(y, x)

    def test_normalizar_a_menos_14_lufs(self):
        fs = 44100
        y, info = v.procesar(self.musica(fs) * 0.2, fs, lufs=-14.0)
        self.assertAlmostEqual(v.sonoridad_integrada(y, fs), -14.0, delta=TOL_LU)
        self.assertLessEqual(v.pico_real_dbtp(y, fs, 16), -1.0 + 0.001)
        self.assertEqual(info["objetivo_lufs"], -14.0)

    def test_lufs_mas_ganancia_por_pista(self):
        fs = 44100
        y, info = v.procesar(self.musica(fs) * 0.2, fs, ganancia_db=3.0, lufs=-20.0)
        self.assertAlmostEqual(v.sonoridad_integrada(y, fs), -17.0, delta=TOL_LU)

    def test_silencio_no_se_normaliza(self):
        with self.assertRaises(v.Error):
            v.procesar(np.zeros((2, 44100)), 44100, lufs=-14.0)


try:
    import pyloudnorm
except ImportError:
    pyloudnorm = None


@unittest.skipIf(pyloudnorm is None, "pyloudnorm no está instalado (comparación opcional)")
class ComparacionPyloudnorm(unittest.TestCase):
    resultados: list = []

    def comparar(self, nombre, x, fs):
        """Con su filtro por defecto (una aproximación del filtro K: unos 0,04 LU menos)
        y con filter_class="DeMan" (los coeficientes exactos de BS.1770)."""
        propio = v.sonoridad_integrada(x, fs)
        ref = pyloudnorm.Meter(fs).integrated_loudness(np.asarray(x).T)
        exacto = pyloudnorm.Meter(fs, filter_class="DeMan").integrated_loudness(np.asarray(x).T)
        type(self).resultados.append((nombre, ref, propio))
        type(self).resultados.append((nombre + " [DeMan]", exacto, propio))
        self.assertAlmostEqual(propio, ref, delta=TOL_LU, msg=nombre)
        self.assertAlmostEqual(propio, exacto, delta=0.01, msg=nombre + " (DeMan)")

    def test_senales(self):
        lim = Limitador()
        for fs in (48000, 44100):
            self.comparar(f"Caso 1 ({fs} Hz)", tonos([(20, -23.0)], fs), fs)
            self.comparar(f"Caso 3 ({fs} Hz)", tonos([(10, -36.0), (60, -23.0), (10, -36.0)], fs), fs)
            self.comparar(f"Caso 5 ({fs} Hz)", tonos([(20, -26.0), (20.1, -20.0), (20, -26.0)], fs), fs)
            for semilla in (1, 2, 3):
                self.comparar(f"Ruido rosa con golpes {semilla} ({fs} Hz)", lim.musica(fs, 20.0, semilla), fs)


def tearDownModule():
    """Con VOLUMEN_INFORME=1 imprime los valores medidos frente a los esperados."""
    import os

    if not os.environ.get("VOLUMEN_INFORME"):
        return
    print("\n\n| Señal | Esperado | Medido | Diferencia |\n|---|---|---|---|")
    for nombre, esperado, valor in SonoridadTech3341.resultados:
        print(f"| {nombre} | {esperado:.1f} LUFS | {valor:.3f} LUFS | {valor - esperado:+.3f} LU |")
    for nombre, esperado, valor, muestra in PicoRealTech3341.resultados:
        print(f"| {nombre} | {esperado:.1f} dBTP | {valor:.3f} dBTP (pico de muestra {muestra:.2f}) | {valor - esperado:+.3f} dB |")
    for nombre, ref, valor in ComparacionPyloudnorm.resultados:
        print(f"| {nombre} vs. pyloudnorm | {ref:.3f} LUFS | {valor:.3f} LUFS | {valor - ref:+.3f} LU |")


if __name__ == "__main__":
    unittest.main(verbosity=2)
