"""Los modelos de guitarra cargan COMPLETOS con la audio-separator instalada.

Se ejecuta con el Python del separador (solo lee; no instala nada):

    python -m unittest discover -s tools/separador/tests -v

Necesita los modelos descargados (GUITARS_MODELS_DIR o tools/separador/modelos);
si faltan, estos tests se saltan con un aviso. Tras actualizar audio-separator,
ejecútalos: si fallan, la separación de guitarras no es fiable con esa versión.
"""

from __future__ import annotations

import os
import sys
import unittest
from pathlib import Path

RAIZ = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(RAIZ))

try:
    import torch  # noqa: F401
    import yaml

    import guitarras
except ImportError as e:  # sin el entorno del separador
    raise unittest.SkipTest(f"Falta el entorno del separador: {e}")

CARPETA = Path(os.environ.get("GUITARS_MODELS_DIR") or RAIZ / "modelos")
if not CARPETA.is_absolute():
    CARPETA = RAIZ.parents[1] / CARPETA


def archivos(clave: str) -> tuple[Path, Path]:
    info = guitarras.MODELOS[clave]
    ckpt, ruta_yaml = CARPETA / info["ckpt"], CARPETA / info["yaml"]
    if not (ckpt.is_file() and ruta_yaml.is_file()):
        raise unittest.SkipTest(f"Modelo {clave} no descargado en {CARPETA}")
    return ckpt, ruta_yaml


def pesos(ckpt: Path) -> dict:
    import torch

    p = torch.load(ckpt, map_location="cpu", weights_only=True)
    return p["state_dict"] if isinstance(p, dict) and "state_dict" in p else p


def config(ruta_yaml: Path) -> dict:
    with open(ruta_yaml, encoding="utf-8") as f:
        return yaml.load(f, Loader=yaml.FullLoader)


class ModelosCompletos(unittest.TestCase):
    def comprobar(self, clave: str) -> None:
        ckpt, ruta_yaml = archivos(clave)
        modelo, _ = guitarras.cargar_modelo(clave, CARPETA, False, torch.device("cpu"))
        esperado = pesos(ckpt)
        propio = modelo.state_dict()

        self.assertEqual(set(propio), set(esperado), "faltan o sobran pesos")
        distintos = [k for k in esperado if tuple(propio[k].shape) != tuple(esperado[k].shape)]
        self.assertEqual(distintos, [], "pesos con otra forma")
        for k in list(esperado)[:20] + list(esperado)[-20:]:
            self.assertTrue(torch.equal(propio[k].cpu(), esperado[k].float()), f"{k} no se cargó")
        print(f"\n  {clave}: {len(esperado)} de {len(esperado)} pesos cargados", end="")

    def test_becruily_carga_completo(self):
        self.comprobar("becruily")

    def test_listra92_carga_completo(self):
        self.comprobar("listra92")


class LaCorreccionEsNecesaria(unittest.TestCase):
    """Sin respetar mlp_expansion_factor los pesos NO encajan: así se sabe que el
    test de arriba detectaría que la corrección dejó de aplicarse."""

    def test_sin_correccion_falla_la_carga(self):
        import audio_separator.separator.uvr_lib_v5.roformer.mel_band_roformer as mbr

        ckpt, ruta_yaml = archivos("listra92")
        cfg = config(ruta_yaml)
        aceptados = set(guitarras.inspect.signature(mbr.MelBandRoformer.__init__).parameters) - {"self"}
        modelo = mbr.MelBandRoformer(**{k: v for k, v in cfg["model"].items() if k in aceptados})
        if cfg["model"].get("mlp_expansion_factor", 4) == 4:
            self.skipTest("el .yaml usa el valor por defecto")
        with self.assertRaises(RuntimeError):
            modelo.load_state_dict(pesos(ckpt), strict=True)

    def test_version_que_ya_pasa_el_factor_no_lo_duplica(self):
        """Si audio-separator llega a pasar mlp_expansion_factor por su cuenta, el
        parche no debe romper (antes daba «multiple values for keyword argument»)."""
        import audio_separator.separator.uvr_lib_v5.roformer.mel_band_roformer as mbr

        ckpt, ruta_yaml = archivos("listra92")
        cfg = config(ruta_yaml)
        original = mbr.MaskEstimator

        def futura(**kw):  # recibe el factor dos veces si el parche lo añadiera sin fusionar
            return original(**kw)

        mbr.MaskEstimator = lambda **kw: futura(**{"mlp_expansion_factor": 4, **kw})
        try:
            modelo = guitarras.construir_modelo(cfg)
        finally:
            mbr.MaskEstimator = original
        modelo.load_state_dict(pesos(ckpt), strict=True)  # y manda el valor del .yaml


if __name__ == "__main__":
    unittest.main(verbosity=2)
