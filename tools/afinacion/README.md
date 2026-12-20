# Detección de la afinación

`afinacion.py detectar` mide la afinación de referencia de una canción
(A4 = 440 Hz). ACR Audio lo llama desde el mezclador (botón **Tono** →
**Corregir a 440**), en segundo plano, con el Python de `tools/acordes`.

## Cómo funciona `detect_tuning()`

- Mezcla en mono a 22 050 Hz las pistas con notas definidas: bajo, guitarras, piano y otros. Nunca usa la batería ni la voz. Sin pistas separadas usa la mezcla.
- Usa `librosa.estimate_tuning()` y, como validación cruzada, `librosa.pyin` sobre notas estables: al menos 0,15 s y una variación máxima de 20 cents.
  - Ignora los silencios y las notas cortas.
  - La rejilla de pyin está alineada con A440 (fmin en una nota exacta, pasos de 2 cents).
- Devuelve:
  - los cents;
  - la referencia en Hz (`440 · 2^(cents/1200)`);
  - una confianza de 0 a 1.
- Si la desviación está dentro de ±5 cents, la canción está «en 440».

La afinación solo distingue ±50 cents: una canción tocada medio tono abajo
(Eb estándar) aparece «en 440». El mezclador lo sugiere a partir de la
tonalidad y los acordes detectados.

El **cambio de tono** no se hace aquí. Se hace en el navegador, en tiempo real,
con SoundTouch (`@soundtouchjs/core`). «Corregir a 440» solo fija el
ajuste fino en −cents.

## Pruebas

```
tools\acordes\.venv\Scripts\python.exe -m unittest discover -s tools/afinacion/tests -v
```

Usan tonos sintéticos:
- 440 Hz queda «en 440»;
- 446 Hz se detecta (+23,5 cents);
- al bajarlo los cents detectados queda dentro de ±3 cents;
- la batería no se usa para medir.
