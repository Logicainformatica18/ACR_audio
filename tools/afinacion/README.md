# Afinación y cambio de tono

`afinacion.py` mide la afinación de referencia de una canción (A4 = 440 Hz),
la corrige y cambia la tonalidad de todas sus pistas, sin cambiar el tempo.
ACR Audio lo llama desde el mezclador (botón **Tono**), en segundo plano, con
el Python de `tools/acordes`.

## Qué hace

- **`detectar`**: `detect_tuning()`.
  - Mezcla en mono a 22 050 Hz las pistas con notas definidas (bajo, guitarras, piano, otros). Nunca usa la batería ni la voz. Sin pistas separadas usa la mezcla.
  - Usa `librosa.estimate_tuning()` y, como validación cruzada, `librosa.pyin` sobre notas estables: al menos 0,15 s y una variación máxima de 20 cents. Ignora los silencios y las notas cortas.
  - Devuelve los cents, la referencia en Hz (`440 · 2^(cents/1200)`) y una confianza de 0 a 1. Si la desviación está dentro de ±5 cents, la canción está «en 440».
- **`transponer`**: `transpose_song()`.
  - Calcula **un único desplazamiento** por pista: semitonos − cents/100. Así la corrección y el cambio de tono se aplican en un solo procesamiento.
  - Usa rubberband con el motor R3 (`--fine`) y `--formant` en la voz. Si falta rubberband, usa `librosa.effects.pitch_shift` con `bins_per_octave=1200`.
  - La batería no se transpone salvo que se pida.
  - El rango es de −12 a +12 semitonos. A partir de ±4 la calidad baja notablemente, sobre todo en la voz.
  - Todas las pistas salen con la misma cantidad de muestras y la misma frecuencia que la primera.
  - Las pistas se procesan en paralelo: rubberband usa un núcleo por proceso.
  - Al final vuelve a medir la afinación de las pistas transpuestas (`verificacion`). Tras corregir, debe quedar dentro de ±3 cents.
- **`exportar`**: arma un ZIP con la mezcla y cada pista en WAV de 24 bits, con nombres como `cancion_+2st_440.wav` y `cancion_+2st_440_vocals.wav`.

Medio tono abajo (Eb estándar) no se puede ver con la afinación, que solo
distingue ±50 cents. El mezclador lo sugiere a partir de la tonalidad y los
acordes detectados.

## Instalar rubberband

`instalar.bat` lo hace solo en Windows. A mano:

| Sistema | Cómo |
| --- | --- |
| Windows | Descarga `rubberband-4.0.0-gpl-executable-windows.zip` de <https://breakfastquay.com/rubberband/> y copia su contenido (`rubberband.exe` y `sndfile.dll`) en `tools\afinacion\bin\`. También puedes indicar otra ruta con `RUBBERBAND_BIN` en el `.env`. |
| macOS | `brew install rubberband` |
| Linux (Debian/Ubuntu) | `sudo apt install rubberband-cli` |
| Linux (Fedora) | `sudo dnf install rubberband` |

En macOS y Linux queda en el `PATH`, y `afinacion.py` lo encuentra solo.

## Pruebas

```
tools\acordes\.venv\Scripts\python.exe -m unittest discover -s tools/afinacion/tests -v
```

Usan tonos sintéticos y comprueban lo siguiente:

- detección de 440 y 446 Hz, y la corrección del de 446 Hz a ±3 cents;
- un La de 440 Hz subido +3 semitonos da ≈523,25 Hz con la misma duración;
- todas las pistas exportadas tienen exactamente la misma cantidad de muestras;
- la batería no cambia por defecto, la elección de pistas, el rango y el ZIP.

## Licencia

rubberband es software libre bajo la licencia GPL (© Particular Programs Ltd).
Se usa como programa externo, igual que ffmpeg, y no se incluye en el repositorio.
