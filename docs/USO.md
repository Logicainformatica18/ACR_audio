# Guía de uso de ACR Audio

Cómo se usa la aplicación una vez instalada. Para instalarla y arrancarla, mira el [README](../README.md).

## Paso a paso

1. Ve a **Canciones** en el menú.
2. **Arrastra** una o varias canciones (MP3, WAV, FLAC, M4A u OGG, hasta 250 MB cada una) a la zona punteada, o haz clic en ella para elegirlas. Cada archivo muestra su barra de subida. Si ya tienes una canción con el mismo nombre y tamaño, te pregunta antes de subirla otra vez (*Omitir* o *Subir de todos modos*).
3. Aparece una ventana que pregunta qué hacer con esos archivos (la elección vale para todos):
   - **Separar pistas**: sube y separa voz, batería, bajo, guitarra, piano y otros con la GPU. Una canción de 4 minutos tarda unos 25 segundos con la RTX 5060 Ti.
   - **Solo subir**: guarda la canción tal cual, sin separar (útil para backing tracks). Se puede separar más tarde.
   - **Detectar acordes**: interruptor que viene marcado según tu preferencia general y que puedes cambiar solo para esta subida.
   - **Recordar y no volver a preguntar**: las próximas subidas usan esa elección directamente. Para que vuelva a preguntar: Configuración → Preferencias → «Al subir canciones: Preguntar cada vez».
   - Con el teclado: **Enter** elige la opción resaltada y **Esc** cancela la subida.
4. Cada fila muestra dos etiquetas: la separación (**Separada**, **Original**, **En cola para separar**, **Separando 45 %**…) y los acordes (**Acordes · B menor**, **Acordes tras separar**, **Acordes 40 %**…). Si aparece **Error**, pulsa **Ver log** para ver el motivo o **Reintentar** para volver a intentarlo.
   - Mientras una canción está **En cola** o **Procesando** puedes pulsar **Cancelar**: se detiene la separación de verdad y se borra lo que llevaba hecho. Queda como **Cancelada**, y luego puedes **Reintentar** o borrarla.
   - Si una separación o una división de guitarra se cuelga (unos minutos sin avanzar), se detiene sola y pasa a **Error** con **Reintentar**. La cola sigue con la siguiente; no hace falta cerrar ninguna ventana.
   - Si se cierran las ventanas de `iniciar.bat` a mitad de un trabajo, al volver a abrirlas se **reanuda solo** lo que faltaba (separación, guitarra, acordes o descarga). Si vuelve a cortarse, queda en **Error** con **Reintentar**.
   - El mezclador también muestra el avance («En cola (puesto N)», «Separando las pistas… 45 %») y **carga las pistas solo** al terminar.
5. Si una canción se queda mucho rato "En cola", comprueba que la ventana de `iniciar.bat` está abierta.
6. Pulsa **Abrir mezclador** (cualquier canción se puede abrir). Si no está separada, verás una sola pista, **Original**, y un botón **Separar pistas**. Si está separada, verás sus pistas, y con **Mostrar la pista original para comparar** aparece también la Original. Las pistas se cargan solas y luego puedes:
   - **▶** reproducir o pausar (o la barra espaciadora), y **⏮** volver al inicio.
   - **M** para silenciar una pista y **S** para escuchar solo esa (puedes combinar varias S). También el control de volumen de cada pista (hasta +12 dB, ver [Subir el volumen](#subir-el-volumen-de-una-pista)) y el volumen general.
   - **Clic** sobre una onda para saltar a ese momento.
   - **Arrastrar** sobre una onda para programar un silencio en esa pista. También puedes escribir los tiempos en "Silencios y zonas activas"; el botón *Ahora* pone el momento actual. La × de cada silencio lo quita.
   - **Zonas activas** (lo contrario): tramos donde la pista **sí** suena; fuera de ellos queda en silencio. Ejemplo: en la guitarra solista marca solo los solos.
     - El botón abajo a la izquierda de cada pista cambia lo que crea el arrastre: **Silencios** o **Zonas activas**. Con **Shift + arrastrar** creas lo otro.
     - Las zonas se ven en verde y lo de fuera, atenuado. Si una pista no tiene zonas, suena completa. Un silencio dentro de una zona gana.
     - **Zonas encendidas / apagadas** (aparece cuando la pista tiene zonas): las apaga sin borrarlas; la pista suena completa. Se guarda con la mezcla.
     - Silencios y zonas: **arrastra** el centro para moverlos, los **bordes** para cambiar su tamaño, **×** para quitarlos; un clic sin arrastrar salta a ese momento. Entran y salen con un fundido de unos 18 ms (sin clics).
     - Se guardan con la canción, en las mezclas guardadas y en lo que exportas. «Mantener mi mezcla en la siguiente» no las copia.
   - **Cortar el final** (para canciones demasiado largas): lleva el cabezal a donde quieres que termine y pulsa **✂ Cortar el final aquí** (a la izquierda de la regla de tiempo). Se corta **toda la canción a la vez** (todas las pistas): no se puede cortar una pista sola.
     - El volumen baja durante los últimos segundos antes del corte (**fundido**, 4 s por defecto; elige de «seco» a 20 s en el selector). Lo que queda después se ve sombreado y no suena.
     - Ajústalo arrastrando la marca **✂** de la regla, o pon el cabezal en otro punto y haz clic en el tiempo del corte para moverlo ahí. La **×** lo quita (vuelve a sonar completa). El audio original no se toca.
     - Funciona junto con mute, solo, volúmenes, silencios y zonas. Se guarda con la canción y con las mezclas guardadas, y se respeta al **exportar**. En la **reproducción continua**, la siguiente canción entra en el corte (con su crossfade).
     - Un clic después del corte lleva al comienzo del fundido, para oír cómo termina.
   - Teclas **1** a **9** para silenciar cada pista e **Inicio** para volver al principio.
7. **No hay botón de guardar**: todo se guarda solo. Arriba a la derecha verás "Guardando…" y luego "Guardado". La próxima vez que abras la canción estará igual que la dejaste.
8. El botón **⬇** de cada pista la descarga en FLAC (por ejemplo `Mi canción - Voz.flac`).
9. **Exportar mezcla** (barra de reproducción): crea un solo archivo con exactamente lo que oyes (mute, solo, volúmenes, silencios y la Original si está visible).
   - Elige **MP3** (320 kbps), **FLAC** o **WAV**, la **canción completa o un tramo** (con *Ahora* pones el momento actual) y el nombre, que se propone solo («Mi canción - sin batería»).
   - En canciones separadas, las **mezclas rápidas** *Sin batería*, *Sin guitarra*, *Sin voz* y *Sin bajo* lo hacen todo con un clic. Si dividiste la guitarra, *Sin guitarra* silencia las dos y aparece *Sin guitarra solista*.
   - La descarga empieza sola. Puedes **Cancelar** mientras se mezcla.
   - Si la mezcla iba a saturar, se baja el volumen de todo por igual (el balance no cambia) y la lista indica cuántos dB.
10. **Mezclas guardadas** (debajo de las pistas): **Guardar esta mezcla** guarda mute, solo, volúmenes, silencios y tramo. Escribe un nombre (doble clic para cambiarlo luego). Con **Cargar** la vuelves a aplicar, con **Exportar** abres el panel con ella y con 🗑 la borras.
11. **Archivos exportados:** cada exportación queda guardada para **Descargar** otra vez. Bórrala con 🗑 cuando no la necesites; la lista muestra cuánto ocupan.

### Afinación y cambio de tono

1. En el mezclador pulsa **Tono** (arriba a la derecha, junto al título). Se abre un panel lateral.
2. **Lo detectado:**
   - la tonalidad original (la del motor de acordes);
   - la **referencia detectada**, por ejemplo «443,2 Hz, +12 cents», con su confianza.
   - Si está dentro de ±5 cents, dice «en 440».
   - Si aún no se midió, pulsa **Detectar afinación** (tarda alrededor de un minuto, en segundo plano).
3. **Semitonos:** de −12 a +12, con − / + o la barra. Debajo aparece la **tonalidad nueva**. A partir de ±4 semitonos avisa que la calidad baja, sobre todo en la voz.
4. **Corregir a 440:**
   - ajusta la afinación junto con los semitonos, en un solo paso (no se procesa dos veces);
   - si la afinación no se midió, se mide antes;
   - al terminar se vuelve a medir y se muestra la **verificación** (debe quedar dentro de ±3 cents).
5. **Pistas que cambian de tono:** por defecto todas menos la **batería**, que suena artificial transpuesta. Puedes marcar o desmarcar cualquiera. Las demás quedan igual y todas siguen sincronizadas.
6. **Aplicar:**
   - se procesa en segundo plano, en la ventana «ACORDES» de `iniciar.bat`; tarda alrededor de la mitad de la duración de la canción;
   - puedes seguir usando el mezclador mientras tanto;
   - al terminar, las pistas se cambian solas por las transpuestas, sin perder el punto donde estabas;
   - el botón muestra el cambio activo, por ejemplo «Tono +2 · 440».
7. **Volver al tono original:** pon 0 semitonos, apaga «Corregir a 440» y pulsa el botón. Es instantáneo. Volver a un tono ya calculado también es instantáneo (se guardan los 3 últimos).
8. **Acordes y tonalidad:**
   - se muestran transpuestos sin volver a analizar (B5-A5-G5 con +2 pasa a C#5-B5-A5);
   - si corriges un acorde mientras hay un cambio activo, escríbelo como lo ves: se guarda en el tono original.
9. **Medio tono abajo (Eb):** la afinación solo ve ±50 cents, así que una canción tocada medio tono abajo aparece «en 440» pero en otra tonalidad. Si la tonalidad o la mayoría de los acordes caen en Eb, Ab, Bb, Db o Gb, aparece el aviso con un atajo **+1 semitono**.
10. **Descargar WAV:** con un cambio activo, baja un ZIP con la mezcla y cada pista en WAV de 24 bits (por ejemplo `Mi_cancion_+2st_440.wav` y `Mi_cancion_+2st_440_vocals.wav`).
11. Silencios, zonas, corte del final, **Exportar mezcla** y la reproducción continua siguen funcionando igual con el tono nuevo. «Comparar con el original» sigue sonando en el tono original.
12. Si vuelves a separar la canción o divides la guitarra, el cambio de tono se descarta (las pistas cambiaron) y hay que aplicarlo de nuevo.

### Acordes

Los acordes se detectan si así lo eliges al subir o con el interruptor **«Detectar acordes automáticamente en canciones nuevas»** (arriba en Canciones y en Preferencias):
- **Con las pistas separadas** (guitarra, bajo, piano y otros, sin batería ni voz) si la canción se separa. En ese caso esperan a que termine la separación.
- **Con el audio original** si elegiste «Solo subir».

Una canción de 5 minutos tarda **unos 7 segundos**. La primera vez tras encender el PC puede tardar medio minuto más.

Para detectarlos después:
- **Detectar acordes** en el menú **⋯** de la canción o en el mezclador (la fila de acordes vacía muestra el botón).
- **Detectar acordes en las que no tienen**, arriba de la lista, las pone todas en cola.
- **Mejorar acordes con pistas separadas** aparece si se detectaron sobre el original y luego separaste la canción. Tus correcciones a mano se conservan.

Mientras se analizan puedes **Cancelar**. En el mezclador verás:

- **Arriba, junto al reloj**, el acorde que suena ahora (grande) y el siguiente (más pequeño).
- **Encima de las pistas**, la fila de acordes de toda la canción, alineada con la línea de tiempo. Debajo, una **vista ampliada** de unos 20 segundos que se mueve mientras suena, con los nombres en grande.
- La **tonalidad** detectada (por ejemplo, "B menor").
- **Mientras se analiza**, los acordes ya detectados aparecen enseguida y el resto se ve rayado con "Analizando… %".
- **Clic** en un acorde: la canción salta a ese momento.
- **Doble clic o clic derecho** en un acorde: puedes **corregirlo** (por ejemplo `Bm`, `F#m7`, `Dmaj7`, `Bsus4`, `C/G`, o `N` si no suena ningún acorde). Los corregidos llevan un punto azul y **se conservan** aunque vuelvas a analizar.
- **Hoja de acordes**: botón *Mostrar hoja*, con todos los acordes en orden y el actual resaltado mientras suena.
- **Volver a analizar**: repite el análisis (pide confirmación). Tus correcciones no se pierden.

Los acordes quedan guardados: la próxima vez que abras la canción salen de la base de datos al instante, sin volver a analizar.

### Guitarra solista y rítmica

La pista «Guitarra» se puede dividir en dos: **Solista** (el solo y las melodías) y **Rítmica** (los acordes y riffs de acompañamiento). Por ejemplo, para silenciar el solo y tocarlo tú encima.

- **En canciones nuevas:** en *Preferencias → Separar guitarra solista y rítmica* elige una opción. Desde entonces, cada separación divide también la guitarra (unos 1,5 minutos más por canción con GPU).
- **En canciones ya separadas:** en el mezclador aparece el recuadro **«Separar la guitarra en solista y rítmica»**. Elige la opción y pulsa **Dividir guitarra**. Verás «en cola» y luego «Dividiendo… N %». Puedes **Cancelar**. Al terminar, la página se recarga sola con las pistas **Rítmica** y **Solista** en lugar de **Guitarra**. Las demás pistas y sus ajustes (volumen, mute, silencios) no cambian.
- **Opciones:**

  | Opción | Cómo lo hace | Tiempo (canción de 6:30, RTX 5060 Ti) |
  |---|---|---|
  | **Mejor calidad** (por defecto) | Saca las guitarras de la mezcla original con el modelo de becruily y las divide con el de listra92 | ~1,5 min |
  | **Más rápido** | Usa la guitarra que ya sacó HTDemucs y la divide con el de listra92 | ~1 min |
  | **Por paneo** | Sin modelo: lo del centro es la solista y lo de los lados la rítmica. Sirve en canciones con las rítmicas abiertas a izquierda y derecha y el solo al centro | segundos |

- La primera vez se descargan los modelos (unos 380 MB).
- **Si falla**, la canción sigue con su guitarra entera y el recuadro muestra el motivo y **Reintentar**.
- **Para volver a la guitarra entera**, vuelve a separar la canción.
- Ningún modelo es perfecto. En partes donde las dos guitarras tocan parecido, algo de una puede oírse en la otra. Solista + Rítmica suman exactamente la guitarra de la que salieron.

**Desde la línea de comandos** (sin la web), con el Python del separador:

```powershell
# Mejor calidad: guitar_lead.wav y guitar_rhythm.wav en la carpeta "salida"
tools\separador\.venv\Scripts\python.exe tools\separador\guitarras.py "D:\Pistas\cancion.mp3" --salida salida

# Más rápido: reutiliza la guitarra que ya sacó htdemucs_6s
tools\separador\.venv\Scripts\python.exe tools\separador\guitarras.py "cancion.mp3" --salida salida --guitarra htdemucs --pista-guitarra "guitar.flac"

# Por paneo (centro = solista, lados = rítmica)
tools\separador\.venv\Scripts\python.exe tools\separador\guitarras.py "cancion.mp3" --salida salida --modo paneo
```

Otras opciones:
- `--guardar-guitarra`: guarda también `guitar.wav` con todas las guitarras.
- `--pcm24`: WAV de 24 bits en vez de float32.
- `--formato FLAC`
- `--solapes 2`: la mitad de tiempo, con una diferencia mínima.
- `--lote 1`: para tarjetas con poca VRAM.
- `--sin-fp16`
- `--cpu`
- `--modelos CARPETA`

Al final imprime el tiempo, el dispositivo usado (GPU o procesador) y la ruta de los archivos. Ver `--help`.

### Subir el volumen de una pista

**En el mezclador:** el control de volumen de cada pista llega hasta **+12 dB**. La primera mitad del deslizador es el volumen de siempre (0–100 %); la segunda es el **refuerzo**, que se muestra en dB y en color ámbar. Doble clic deja la pista al 100 %.
- Con refuerzo actúa un **limitador** en la salida para que no sature. Al exportar, la mezcla queda con el pico real en **−1 dBTP** como máximo, sin recortar la onda (el aviso indica cuánto bajó los picos).
- Sin refuerzo todo suena y se exporta igual que antes.

**Desde la línea de comandos**, con el Python del separador. Las pistas originales nunca se sobrescriben:

```powershell
# Al dividir la guitarra: solista +6 dB y rítmica +3 dB (y limitador a -1 dBTP)
tools\separador\.venv\Scripts\python.exe tools\separador\guitarras.py "cancion.mp3" --salida salida --gain-lead 6 --gain-rhythm 3

# Pistas que ya tienes: llevarlas a -14 LUFS (en la carpeta "subidas", WAV de 24 bits)
tools\separador\.venv\Scripts\python.exe tools\separador\volumen.py guitar_lead.wav guitar_rhythm.wav --salida subidas --lufs -14 --pcm24

# Cualquier pista por su nombre: vocals.wav +4,5 dB
tools\separador\.venv\Scripts\python.exe tools\separador\volumen.py vocals.wav --salida subidas --gain vocals=4.5

# Solo medir (LUFS, pico real y pico de muestra)
tools\separador\.venv\Scripts\python.exe tools\separador\volumen.py vocals.wav --medir
```

- `--lufs -14` lleva cada pista a esa sonoridad. Si además das una ganancia, se suma: `--lufs -14 --gain-lead 3` deja la solista en −11 LUFS.
- `--techo -1` es el pico real máximo (por defecto −1 dBTP). Después de subir el volumen **siempre** actúa el limitador; si no hace falta, no cambia nada.
- Salida WAV float32, o 24 bits con `--pcm24`.
- Al final imprime, por pista, la sonoridad antes y después, la ganancia, el pico real y cuánto bajó el limitador.

### Reproducción continua (carpeta como lista)

1. En el mezclador, debajo del título, aparece **«Lista de la carpeta · 3 de 12»** si la canción comparte carpeta con otras (o con las demás «sin carpeta»). El orden es el de la lista de canciones.
2. Activa **Reproducción continua**: al terminar una canción empieza sola la siguiente. **Aleatorio** baraja la lista (empieza por la actual) y **Repetir** cambia entre no / toda la lista / esta canción.
3. **Crossfade** de 0 a 12 s: durante ese tiempo suenan las dos; la que termina baja y la siguiente sube. Con **0 (corte directo)** la siguiente entra exactamente al acabar la música, sin hueco. Los silencios del final y del principio (por debajo de −45 dBFS) no se esperan.
4. Cada canción suena con **su propia mezcla guardada** (mute, solo, volumen y silencios). Si marcas **«Mantener mi mezcla en la siguiente»**, la siguiente usa tu volumen, mute y solo actuales por tipo de pista (la solista con la solista). Esa mezcla heredada no se guarda en ella salvo que la cambies.
5. La siguiente se **precarga 20 s antes** del crossfade («precargando…» → «siguiente · lista»), así no hay pausa al cambiar. Al cambiar, el mezclador pasa a la nueva canción sin cortar el audio.
6. **⏮ / ⏭** junto a Reproducir: Anterior vuelve al principio (pulsándolo en los primeros 3 s va a la canción anterior); Siguiente salta con un crossfade corto (máx. 2 s). También puedes hacer clic en cualquier canción de la lista.
7. Durante el crossfade el limitador de salida actúa sobre la **suma** de las dos canciones, para que no sature.
8. Los ajustes (continua, aleatorio, repetir, crossfade, mantener mezcla) se recuerdan en este navegador.
   - **Dónde están:** en la barra de Reproducir, en una línea: «Ahora: … · Siguiente: …», el interruptor de continua, **Lista (1 de 11)** y ⚙ (crossfade, aleatorio, mantener mi mezcla y repetir). **Lista** abre un panel lateral que baja hasta la canción que suena; se cierra con Esc o clic fuera.
9. **Desde la lista de canciones:** clic derecho en una carpeta → **Reproducir todo** (en orden) o **Reproducir en aleatorio**. Abre el mezclador con la primera (o una al azar), activa la reproducción continua y empieza a sonar. Solo entran las canciones de esa carpeta (no las de sus subcarpetas) que ya tienen audio.
10. **Crossfade de video:** si las dos canciones tienen video, durante el crossfade el de la que termina se desvanece encima del de la siguiente. Con crossfade 0, el corte es directo.

### Video de YouTube en el mezclador

1. Al importar de YouTube, después del audio se descarga también el **video sin sonido** (hasta 720p, `YOUTUBE_VIDEO_QUALITY`) en la carpeta de la canción. Con `YOUTUBE_VIDEO=off` no se descarga. Si falla, la canción no cambia.
2. En el mezclador aparece a la derecha de las pistas (arriba en pantallas angostas, con un 25 % de la altura como máximo), **sincronizado con el audio**: reproducir, pausar y saltar lo mueven. Los silencios programados solo bajan pistas, así que el video sigue. Si se desfasa más de ~50 ms, se corrige solo (acelerando o frenando un poco; si es más de medio segundo, salta).
3. **Tamaño:** el botón alterna **Pequeño** (unos 380 px) → **Mediano** (unos 640 px) → **pantalla completa** (Esc para salir; vuelve a pequeño). **Flotante** lo saca encima de todo; arrástralo y se queda en la esquina más cercana; **Acoplar** lo devuelve junto a las pistas. El ojo lo oculta. Todo se recuerda en este navegador.
4. Si aún no tiene video: «Descargar video»; si falló: «Reintentar». Las canciones subidas como archivo se ven como siempre.
5. Con la **reproducción continua**, cada canción muestra su video al pasar a ella.
6. Para las canciones ya importadas: `php artisan youtube:videos --simular` dice cuánto ocuparían (pregunta a YouTube, sin descargar) y `php artisan youtube:videos` los pone en la cola de descargas (con `YOUTUBE_DELAY` entre uno y otro; los baja la ventana de descargas de `iniciar.bat`).

### Agregar canciones desde YouTube

1. En **Canciones**, pega un enlace en **«Pegar enlace de YouTube»** (al pegarlo busca solo) o pulsa **Buscar**.
2. **Un video:** verás su miniatura, título, canal y duración. Pulsa **Agregar**.
3. **Una lista:** se muestran sus videos **sin descargar nada todavía**, con casillas, **Seleccionar todo** y **Ninguno**. Marca los que quieras y pulsa **Agregar N**. Los que ya tienes aparecen desmarcados con «ya la tienes».
4. **Si el enlace trae un video y una lista**, te pregunta cuál de los dos quieres.
5. Se abre la misma ventana de la subida: **Separar pistas** o **Solo subir**, **Detectar acordes** y la carpeta de destino. Con una lista, propone crear una carpeta con su nombre.
6. Cada canción pasa por **En cola para descargar → Descargando N % → (separar / acordes)**. Se descarga en **FLAC**, sin pérdida. Puedes **Cancelar** o **Reintentar**.
   - Entre una descarga y la siguiente se esperan unos segundos (8 por defecto, `YOUTUBE_DELAY`), para que YouTube no te limite.
   - **Con una lista** (o varios videos) aparece un panel con el avance: **«12 de 50»**, la canción que se descarga y cuántas fallaron. Las que fallan se saltan y la lista sigue; luego puedes reintentarlas una por una.
   - **Pausar** saca de la cola las que faltan (la que se está descargando termina); **Reanudar** las devuelve en su orden. **Cancelar pendientes** cancela las que faltan.
   - Al terminar, el panel queda como resumen: ciérralo con la **X**.
   - Se pueden importar hasta **1000 videos** de una vez (`YOUTUBE_MAX_BATCH`).
7. El título del video es el nombre de la canción: puedes cambiarlo con doble clic. El ícono rojo de YouTube junto al nombre abre el video original.
8. Si las descargas fallan con «yt-dlp parece desactualizado», ve a **Configuración → Preferencias → Actualizar yt-dlp**, o ejecuta `php artisan youtube:actualizar`.

### Organizar tus canciones

- **Carpetas** (barra de la izquierda; en el móvil, botón «Carpetas»):
  - **+ Carpeta** crea «Nueva carpeta» con el nombre listo para escribir encima. Si tienes una carpeta abierta, la crea dentro. Admite hasta 3 niveles, por ejemplo *Metal › Satriani › Surfing*.
  - **Clic derecho** en una carpeta: renombrar, nueva subcarpeta, color (8 colores), nota (por ejemplo «afinación Eb»), mover a… y borrar.
  - **Arrastrar** una carpeta encima de otra la mete dentro; soltarla entre dos carpetas la reordena.
  - **Borrar una carpeta no borra sus canciones**: pasan a la carpeta superior o a «Sin carpeta». Se puede deshacer.
  - Si subes canciones con una carpeta abierta, se guardan ahí. En la ventana de subida puedes cambiar el destino.
- **Mover canciones:** arrástralas hasta una carpeta del árbol (si hay varias seleccionadas, se mueven todas) o usa **Mover a…** (clic derecho, menú ⋯ o barra de selección), con buscador.
- **Seleccionar varias:** Ctrl + clic, Mayús + clic (rango), la casilla de cada fila o Ctrl + A. Aparece una barra con *Mover a…*, *Separar*, *Detectar acordes* y *Borrar*.
- **Renombrar en el sitio:** doble clic (o F2) sobre el nombre de una canción, carpeta o pista del mezclador. Enter guarda, Esc cancela y hacer clic fuera también guarda. Si dejas vacía una pista del mezclador, recupera su nombre original.
- **Clic derecho** en una canción: abrir, renombrar, mover a…, separar, detectar acordes, descargar el original y borrar.
- **Deshacer:** tras mover, renombrar o borrar aparece abajo un aviso con **Deshacer**. También **Ctrl + Z**. Las canciones borradas se pueden recuperar durante un minuto.
- **Atajos de teclado** (pulsa **?** para verlos): F2 renombrar, Supr borrar, Ctrl + A seleccionar todo, Enter abrir en el mezclador, ↑ ↓ moverse, Ctrl + Z deshacer y Esc quitar la selección.
- **Buscar:** busca en **todas las carpetas** e indica en cuál está cada canción. No importan las tildes ni las mayúsculas.
- **Ordenar:** más recientes, por título o por estado. Se recuerda.
- **Filtrar:** Todas, Separadas, Solo original, Con acordes o Sin acordes, dentro de la carpeta abierta.
- **Separar pistas** de una canción subida con «Solo subir»: botón **⋯** → *Separar pistas*.
- **Borrar:** pide confirmación y elimina el archivo original, las pistas y los ajustes. No se puede borrar una canción mientras se está separando: cancélala primero.

### Preferencias

En **tu nombre (abajo a la izquierda) → Configuración → Preferencias** puedes elegir:
- qué hacer al subir canciones (preguntar cada vez, separar siempre o solo subir siempre)
- si detectar acordes automáticamente en las canciones nuevas
- el modelo de separación (solo aparecen los descargados)
- si separar también la guitarra en solista y rítmica, y cómo (ver [Guitarra solista y rítmica](#guitarra-solista-y-rítmica))
- el orden de la lista
- el volumen general del mezclador
- si quieres atajos de teclado

En **Contraseña** puedes cambiar tu contraseña.
