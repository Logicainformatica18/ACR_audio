# Arquitectura

## Estructura del proyecto (lo propio de ACR Audio)

```
app/
  Console/Commands/CrearUsuario.php   php artisan usuario:crear
  Models/
    User.php                          + songs(), preference(), preferences()
    Song.php                          canción + rutas de sus archivos
    Track.php                         pista separada
    TrackSetting.php                  volumen / mute / solo de una pista
    ScheduledSilence.php              silencio programado de una pista
    Mix.php, MixExport.php            mezclas guardadas y archivos exportados
    UserPreference.php                preferencias del usuario
    Chord.php                         acorde de una canción (inicio, fin, nombre, confianza, editado)
  Jobs/
    SeparateSong.php                  cola "separation": separa, calcula ondas y encola los acordes
    AnalyzeChords.php                 cola "acordes": ejecuta el motor y guarda cada acorde al llegar
    SplitGuitars.php                  cola "separation": divide la pista guitar en guitar_rhythm + guitar_lead
  Services/
    Separator.php                     envoltorio de audio-separator (rutas, modelos disponibles y descarga)
    GuitarSplitter.php                envoltorio de tools/separador/guitarras.py (solista / rítmica)
    GpuMemory.php                     reconoce «sin memoria» en la salida de un proceso; un reintento y mensaje claro
    ChordEngine.php                   envoltorio de tools/acordes/acordes.py
    Waveform.php                      forma de onda precalculada con ffmpeg
  Console/Commands/
    AnalizarAcordes.php               php artisan acordes:analizar
    CalcularOndas.php                 php artisan ondas:calcular
  Http/Controllers/ChordController.php  avance del análisis, corregir, volver a analizar
config/
  audio.php                           límites de subida, motores de separación y acordes, modelos, pistas
  filesystems.php                     disco "audio"
lang/es/                              mensajes de Laravel en español
resources/js/
  lib/navigation.ts                   menú lateral
  lib/mixer/export.ts                 exportar mezcla: plan, nombre, render offline, anti-saturación, WAV
  lib/mixer/limiter.ts                refuerzo hasta +12 dB: deslizador, compresor del reproductor y limitador de pico real
  lib/mixer/chords.ts                 acordes: tipos, búsqueda del actual, consulta del avance
  components/mixer/chord-*.tsx        fila de acordes, vista ampliada, hoja y ventana de corrección
  pages/…                             páginas React (Inertia)
tools/acordes/                        motor de acordes en Python (con su propio .venv, fuera de git)
  acordes.py                          recibe pistas, escribe eventos JSON por la salida estándar
  btc/modelo.py                       BTC adaptado (solo inferencia), licencia MIT en btc/LICENSE
  descargar_modelos.py                descarga y verifica los pesos (SHA-256) a modelos/
  instalar.bat, requirements.txt      instalación del entorno
tools/separador/                      motor de separación: requirements.txt / requirements-cpu.txt / constraints.txt
  guitarras.py                        guitarra solista / rítmica (becruily + listra92, o paneo; ver DECISIONES G1-G9)
  volumen.py                          ganancia, LUFS (BS.1770) y limitador de pico real (ver DECISIONES V1-V8)
  tests/                              tests de Python: carga de los modelos y medición/limitador contra EBU Tech 3341
                                      (.venv y modelos/ fuera de git; los crea instalar.bat)
tools/youtube/                        motor de YouTube (yt-dlp + Deno, con su propio .venv)
database/seeders/DemoUserSeeder.php   usuario demo (solo APP_ENV=local)
instalar.bat → instalar.ps1           instalación completa en una PC nueva (ver README)
iniciar.bat                           arranca los 3 trabajadores de la cola
docs/                                 esta documentación (USO.md = guía de uso)
```

## Tablas

| Tabla | Qué guarda | Relación |
|---|---|---|
| `users` | Usuarios (`name`, `email`, `password`, `remember_token`) | — |
| `user_preferences` | Preferencias: `master_volume` (volumen general del mezclador), `separation_model` (null = el del `.env`), `songs_sort` (orden de la lista: `recent`, `title`, `status`) y `keyboard_shortcuts` | 1 a 1 con `users` (`user_id` único, borrado en cascada) |
| `songs` (canciones) | `title`, `original_name` (solo informativo), `original_ext`, `original_size`, `duration`, `status`, `model`, `log`, `error`, `queued_at`/`started_at`/`finished_at`. **Guitarra solista / rítmica:** `guitar_split` (opción: `becruily`, `htdemucs`, `paneo` o null), `guitar_status` (null, `pending`, `processing`, `ready`, `failed`, `canceled`), `guitar_error`, `guitar_pid`. **Análisis de acordes:** `chords_status` (null = nunca analizada, `pending`, `processing`, `ready`, `failed`), `chords_progress` (0–100), `chords_model`, `chords_key` (tonalidad, "B menor"), `chords_error`, `chords_started_at`/`chords_finished_at` | N a 1 con `users` (cascada) |
| `tracks` (pistas) | `stem` (vocals, drums… y **`original`**, que apunta al archivo subido), `label` (nombre puesto por el usuario; null = el de su tipo), `file_name` (generado por el servidor), `size`, `position` (la original va en 100) y `peaks` (forma de onda: 4000 bytes 0–255 en base64) | N a 1 con `songs` (cascada). Único por (`song_id`, `stem`) |
| `folders` (carpetas) | `name`, `color` (red, orange, amber, green, teal, blue, violet o pink), `note`, `position` (orden entre hermanas), `parent_id` (hasta 3 niveles) y `deleted_at` (papelera para deshacer) | N a 1 con `users` (cascada). `songs.folder_id` apunta aquí (null = «Sin carpeta») |
| `chords` (acordes) | `start_seconds`, `end_seconds`, `chord` (notación de guitarrista: `Bm`, `F#m7`, `N` = sin acorde), `confidence` (0–1, null si es manual) y `edited` (corregido a mano) | N a 1 con `songs` (cascada). Índice (`song_id`, `start_seconds`) |
| `track_settings` (ajustes de pista) | `volume` (0–1), `muted` y `solo` | 1 a 1 con `tracks` (cascada). Si no existe, el modelo devuelve 1 / false / false |
| `scheduled_silences` (silencios programados) | `start_seconds` y `end_seconds` | N a 1 con `tracks` (cascada) |
| `mixes` (mezclas guardadas) | `name` y `settings` (JSON: `master`, `tracks[{id, volume, muted, solo}]`, `silences[{track_id, start, end}]`, `show_original`, `range`) | N a 1 con `songs` (cascada) |
| `mix_exports` (archivos exportados) | `name` (legible), `format` (wav/flac/mp3), `file_name` (`{id}.{ext}`, lo pone el servidor), `size`, `duration`, `range_start`/`range_end`, `gain_applied` (ganancia anti-saturación) | N a 1 con `songs` (cascada); `mix_id` → `mixes` (null al borrar la mezcla) |
| `jobs`, `failed_jobs`, `job_batches` | Cola de trabajos (driver `database`) | — |
| `sessions`, `cache`, `password_reset_tokens` | Infraestructura de Laravel | — |

Al borrar un usuario se borran en cascada sus canciones, pistas, ajustes y silencios **en la base de datos**. Sus archivos los borra el evento `User::deleting`, que elimina `audio/{user_id}`. Al borrar una canción, `SongController@destroy` elimina `audio/{user_id}/{song_id}`.

### Estados de una canción (`songs.status`)

| Valor | En pantalla | Significado |
|---|---|---|
| `none` | Original | Subida con «Solo subir»: separación no solicitada (se puede pedir después) |
| `pending` | En cola | Subida y esperando al worker |
| `processing` | Procesando | audio-separator está trabajando |
| `ready` | Lista | Pistas disponibles en el mezclador |
| `failed` | Error | Ver `error` (resumen) y `log` (salida completa) |
| `canceled` | Cancelada | El usuario la canceló; se puede reintentar o borrar |

Mientras separa, el job guarda `process_pid` (el proceso de audio-separator) y actualiza `heartbeat_at` cada 2 s. Los acordes usan `chords_pid` y `chords_heartbeat_at`.

### Vigilante (`QueueWatchdog`)

```
Queue::looping (cada worker, como mucho cada 10 s)  ─┐
GET /songs, /songs/status, /songs/{id}/chords       ─┴─► QueueWatchdog::check()
  canciones "processing" sin latido desde hace 30 s (o acordes "processing" igual):
    1. taskkill /F /T del PID, SOLO si su línea de comandos contiene {usuario}\{canción}\
    2. status = failed + mensaje claro; borra work/ (reintentando unos segundos)
    3. libera el bloqueo WithoutOverlapping (audio-separator / chord-engine)
    4. quita de la tabla jobs el trabajo de esa canción
  divisiones de guitarra "processing" sin latido (caché guitar-beat:{id}) desde hace 90 s:
    lo mismo con guitar_pid y la carpeta guitarras/ (la guitarra entera se queda)
```

### Formato de las pistas (`StemEncoder`)

```
audio-separator --output_format WAV ─► work/vocals.wav …  ┐
guitarras.py --formato WAV --pcm24  ─► guitarras/*.wav    ┴─► StemEncoder::toFlac16 (FFmpeg, -sample_fmt s16, sin dither)
                                                              comprueba FLAC + 16 bits + misma duración ─► stems/{pista}.flac
```

Si una pista no se puede codificar, se guarda la de trabajo y el log lo avisa. Los originales no pasan por aquí. `php artisan audio:flac16 [--simular]` convierte las pistas antiguas y salta las canciones en proceso.

### Recuperación al arrancar (`QueueRecovery`, `php artisan audio:recuperar`)

`iniciar.bat` la ejecuta antes de cada `queue:work`, y tiene un candado para que las tres ventanas no la hagan a la vez. Reanuda **una vez** (lo recuerda 6 h en la caché `recovery:{paso}:{id}`):

- separación, guitarra, acordes o descarga «processing» sin latido, o «failed» con el mensaje de interrupción del vigilante (últimas 24 h) → mata el proceso, borra lo hecho a medias y vuelve a encolar;
- «pending» sin trabajo en `jobs`, o con uno reservado hace más de 60 s (worker muerto) → vuelve a encolar;
- canción separada con la división pedida (`guitar_split`) que nunca se encoló, y acordes `waiting` con la separación terminada → los lanza.

La segunda interrupción, o si falta el original o la guitarra entera, deja un error claro con Reintentar.

Los workers comparan además la huella del código (`WorkerCodeVersion`) entre trabajo y trabajo. Si cambió, piden el reinicio (`illuminate:queue:restart`) y `iniciar.bat` los vuelve a abrir en 5 s con el código nuevo. Cada ventana desactiva su modo de edición rápida con `tools/consola-sin-edicion-rapida.ps1`.

Dentro del job, un bucle cada 0,25 s lee la salida, escribe el latido, mira si la canción se canceló (detiene el proceso y limpia) y si lleva `SEPARATOR_STALL_TIMEOUT` s (180) sin salida nueva (colgado: lo detiene y marca Error).

## Almacenamiento de archivos

- Disco de Laravel **`audio`**, definido en `config/filesystems.php`. Es privado: no tiene URL pública.
- Carpeta base: `AUDIO_STORAGE_PATH` del `.env`. Si está vacío, se usa `storage/app/private/audio`. Admite rutas absolutas (`D:\audios`) o relativas al proyecto.
- Estructura:
  ```
  {base}/{user_id}/{song_id}/original.{mp3|wav|flac|m4a|ogg}
  {base}/{user_id}/{song_id}/stems/{vocals|drums|bass|guitar|piano|other}.flac
  (con la guitarra dividida: guitar_rhythm.flac y guitar_lead.flac en lugar de guitar.flac)
  ```
- **Las rutas se construyen solo con ids numéricos y nombres fijos del servidor.** El nombre que escribe el usuario (`title`) y el nombre original del archivo (`original_name`) se guardan en la base de datos y nunca forman parte de una ruta.
- La carpeta está en `.gitignore`, igual que cualquier `*.mp3`, `*.wav`, `*.flac`, `*.m4a` y `*.ogg`.

## Subida de audios

```
Navegador (upload-dropzone.tsx)                 Servidor
  arrastrar archivos ─► validar ext/tamaño
  por cada archivo, en orden:
    POST /songs (multipart, 1 archivo) ───────► StoreSongRequest: extensión + MIME real + tamaño
       barra de progreso (onUploadProgress)     SongPolicy@create
                                                transacción:
                                                  crear fila songs (status = pending)
                                                  guardar {user}/{song}/original.{ext}
    ◄──────────────────────────────── 201 { song }
  recargar la lista (router.reload only: songs)
```

Límites que debe cumplir un archivo, de menor a mayor:

| Límite | Valor | Dónde |
|---|---|---|
| `AUDIO_MAX_UPLOAD_MB` | 250 MB | `.env` (validación de Laravel) |
| `upload_max_filesize` | 256M | `php.ini` de Herd |
| `post_max_size` | 260M | `php.ini` de Herd |
| `client_max_body_size` | 260M | `herd.conf` de nginx (Herd) |

## Cola de separación

```
POST /songs ──► SeparateSong::dispatch($song)  ──► tabla jobs (cola "separation")
                                                       │
iniciar.bat ─► php artisan queue:work --queue=separation (1 worker = 1 canción a la vez)
                                                       │
SeparateSong::handle()
  1. comprueba exe, carpeta de modelos y que el modelo esté descargado (si no, Error)
  2. status = processing, started_at
  3. Symfony Process (sin shell, timeout SEPARATOR_TIMEOUT):
       audio-separator.exe {base}\{u}\{s}\original.ext -m htdemucs_6s.yaml
         --model_file_dir … --output_dir {base}\{u}\{s}\work --output_format FLAC
         --custom_output_names {"Vocals":"vocals",…}
     · cada 1,5 s: % de la barra de progreso → caché "song-progress:{id}"
  4. éxito: mueve work/*.flac → stems/{stem}.flac, crea filas en tracks,
            forma de onda de cada pista (Waveform, ffmpeg) → tracks.peaks,
            duración con ffprobe, status = ready, guarda log,
            y encola el análisis de acordes (cola "acordes")
     error: status = failed, error = línea más útil del log, log completo
  5. borra work/
```

- `WithoutOverlapping('audio-separator')` impide dos separaciones simultáneas aunque haya dos workers.
- `retry_after` de la cola database = `SEPARATOR_TIMEOUT` + 300 s.
- Si el job lanza una excepción inesperada, `failed()` marca la canción como Error.

### Estado en vivo (polling)

La página Canciones llama a `GET /songs/status` cada 2,5 s **solo** mientras alguna canción está en cola o procesando. La respuesta incluye, por canción:
- `status`
- `progress`: % mientras se procesa
- `queue_position`: puesto en la cola, contando la que se está procesando

Cuando una termina (Lista o Error), la lista se recarga.

## Subida flexible: dos procesos independientes

```
POST /songs (mode, chords)
  ├─ siempre: guarda original.{ext} + pista "original" (onda con ffmpeg)
  ├─ mode=separate → status=pending  → SeparateSong (cola "separation")
  │                   chords=1 → chords_status=waiting (sin job: espera a la separación)
  └─ mode=upload   → status=none     (duración con ffprobe)
                      chords=1 → chords_status=pending → AnalyzeChords (con el ORIGINAL)

SeparateSong termina:  bien → acordes "waiting" → pending + AnalyzeChords (con las PISTAS)
                       falla → acordes "waiting" → se analizan con el original
                       cancelada → acordes "waiting" → canceled
```

Estados de los acordes (`songs.chords_status`): `null` (no solicitados), `waiting`, `pending`, `processing`, `ready`, `failed` y `canceled`. `chords_source` indica si se detectaron sobre `original` o `stems`. Si la canción está separada y sus acordes vienen del original, se ofrece «Mejorar acordes con pistas separadas».

Preferencias (`user_preferences`): `chords_auto` (detectar acordes en canciones nuevas; por defecto sí) y `upload_mode` (`null` = mostrar el modal; `separate` o `upload` = recordado).

## Descargas de YouTube (cola `descargas`)

```
"Pegar enlace" ─► POST /youtube/inspect ─► YoutubeEngine::parseUrl (solo hosts de YouTube; IDs con regex estrictas)
                                          └─► youtube.py info video ID | info lista ID   (yt-dlp, sin descargar)
modal (Separar / Solo subir, acordes, carpeta) ─► POST /youtube/import
   └─ canción: status=none, download_status=pending, youtube_id, source_url, download_then_*  ─► DownloadYoutube

iniciar.bat, ventana 3 ─► php artisan queue:work --queue=descargas   (una descarga a la vez)
DownloadYoutube::handle()
  youtube.py descargar ID {base}\{u}\{s}   → bestaudio → FFmpeg → original.flac   (eventos JSON en vivo)
  latido, cancelar, cuelgue (180 s), errores claros
  fin: pista "Original" + onda + duración → download_status=ready
       → download_then_separate ? SeparateSong   · download_then_chords ? acordes (esperan a la separación)
```

Columnas en `songs`: `youtube_id`, `source_url`, `channel`, `thumbnail_url`, `download_status` (null = subida desde el PC), `download_progress`, `download_error`, `download_pid`, `download_heartbeat_at`, `download_then_separate` y `download_then_chords`. Motor: `tools/youtube/youtube.py` en su propio `.venv` (yt-dlp, yt-dlp-ejs y Deno). Variables: `YOUTUBE_PYTHON`, `YOUTUBE_SCRIPT`, `YOUTUBE_TIMEOUT` y `YOUTUBE_STALL_TIMEOUT`.

## Cola de acordes

```
SeparateSong (al terminar) ─► Song::queueChordAnalysis()
                                chords_status = pending ─► AnalyzeChords (cola "acordes")
                                                              │
iniciar.bat, ventana 2 ─► php artisan queue:work --queue=acordes  (en paralelo a la de separación)
                                                              │
AnalyzeChords::handle()
  1. comprueba el motor (python, script y pesos); si falta algo → failed con el motivo
  2. pistas de entrada: guitar + bass + piano + other (sin drums ni vocals)
  3. borra los acordes automáticos (los editados a mano se quedan); status = processing
  4. Symfony Process (sin shell, timeout CHORDS_TIMEOUT):
       tools\acordes\.venv\Scripts\python.exe tools\acordes\acordes.py guitar.flac bass.flac piano.flac other.flac
         --modelo btc-large --modelos-dir tools\acordes\modelos
     callback en vivo, una línea JSON por evento:
       {"tipo":"acorde",...}     → INSERT en chords, recortado alrededor de los editados
       {"tipo":"progreso",...}   → songs.chords_progress (máx. 2 veces por segundo)
       {"tipo":"tonalidad",...}  → songs.chords_key (solo si cambia)
       {"tipo":"error",...}      → mensaje para chords_error
       {"tipo":"fin"}            → status = ready, progress = 100
```

### Motor (`tools/acordes/acordes.py`)

1. Mezcla las pistas en mono y las convierte a 22 050 Hz.
2. Ventanas de 10 s (108 cuadros CQT de 144 bins, como en el entrenamiento de BTC) que avanzan de 2,5 s en 2,5 s. Las probabilidades de las ventanas que se solapan se promedian con más peso en el centro.
3. Cada **bloque** son 4 ventanas (unos 10 s nuevos) que se procesan juntas en la GPU. Lo que ya no recibirá más ventanas se suaviza, se une y se **entrega**, salvo los últimos 2 s.
4. Normaliza los nombres a notación de guitarrista y re-estima la tonalidad en cada bloque.

Una canción de 5 minutos tarda unos 7 s en total: unos 3–4 s en cargar Python, torch y librosa, y unos 3 s de análisis en la GPU.

## Mezclador y cómo se sirven los audios

```
GET /songs/{id}  (MixerController@show, policy view, solo canciones "ready")
  └─ props: song, tracks[{id, stem, label, color, url, peaks, volume, muted, solo, silences[]}],
            preferences{master_volume, keyboard_shortcuts},
            analysis{status, progress, key, model, error}, chords[{id, start, end, chord, confidence, edited}]
            (acordes leídos de la BD: aparecen al instante, sin volver a analizar)

  · si analysis.status es pending/processing: GET /songs/{id}/chords cada 2 s hasta que termine
  · peaks (si existe) se dibuja al abrir, antes de descargar el audio
  · acorde actual: búsqueda binaria en cada fotograma; se resalta sin re-renderizar React

Navegador (pages/songs/mixer.tsx + lib/mixer/engine.ts)
  1. por cada pista (2 a la vez): fetch(url) con % → decodeAudioData → AudioBuffer
  2. AudioContext → GainNode por pista → GainNode general → compresor (limitador) → altavoces
     (volumen por pista 0 a 3,981 = +12 dB; el compresor solo actúa si alguna pasa de 1, ver DECISIONES V8)
  3. reproducir: un AudioBufferSourceNode por pista, todos con el mismo start(when, offset)
  4. mute/solo/volumen/silencios: setTargetAtTime() sobre la ganancia de cada pista
     (los silencios se agendan por adelantado en el tiempo del AudioContext)

GET /songs/{id}/tracks/{track}/audio  (MixerController@audio)
  · auth + policy view + scopeBindings (la pista pertenece a la canción)
  · BinaryFileResponse: 200 completo o 206 con Range; Content-Type audio/flac
  · Cache-Control: private (el navegador puede reutilizarlo; los proxies no)
```

### Guardado automático

```
cambio (M, S, volumen, silencio, volumen general)
  └─ 0,7 s sin más cambios ─► PUT /songs/{id}/mixer  (JSON con el estado COMPLETO)
                                 SaveMixerRequest valida (pistas de la canción, rangos…)
                                 transacción:
                                   track_settings: updateOrCreate por pista
                                   scheduled_silences: borrar los de la canción + insertar
                                   user_preferences.master_volume
salir de la página con cambios pendientes ─► fetch keepalive con el mismo PUT
```

### Exportar mezcla

```
Navegador (lib/mixer/export.ts)
  1. buildMixPlan: pistas visibles que mute/solo dejan sonar, volumen > 0,
     silencios unidos y recortados al tramo
  2. renderMix: OfflineAudioContext con el mismo grafo del reproductor
     (ganancia por pista → general; silencios con setTargetAtTime y SILENCE_TAU)
     · progreso: suspend() cada 5 % · Cancelar: AbortSignal
  3. con refuerzo (+dB): limitador de pico real a -1 dBTP (applyBoostLimiter → limitTruePeak)
     pico > 0,98 → ganancia común 0,97/pico (antiClipGain) → encodeWav (PCM 16 bits)
  4. POST /songs/{id}/exports (multipart: file, format, name, range, gain_applied, mix_id)

Servidor (MixExportController@store, policy de la canción)
  · valida WAV (tipo + cabecera RIFF/WAVE), formato y nombre
  · ffmpeg → audio/{usuario}/{canción}/exports/{id}.{mp3|flac|wav}
    (libmp3lame 320k · flac · pcm_s16le; metadato title)
  · responde {export} con download_url → el navegador inicia la descarga
```

## Rutas web

| Método | Ruta | Qué hace |
|---|---|---|
| GET | `/songs` | Lista y zona de subida |
| POST | `/songs` | Sube un archivo. `mode` = `separate` (la encola para separar) o `upload` (solo la guarda); `chords` = 0/1. Si faltan, usa las preferencias |
| POST | `/songs/move` | Mueve canciones (`song_ids`) a una carpeta (`folder_id`; null = «Sin carpeta») |
| POST | `/songs/bulk` | Acción en lote (`separate`, `chords` o `delete`) sobre `song_ids`; salta las que no aplican |
| POST | `/songs/restore` | Deshacer borrados: saca canciones de la papelera (60 s) y vuelve a encolar lo que estaba en cola |
| GET | `/songs/{id}/download` | Descarga el archivo original como «Título.ext» |
| PATCH | `/songs/{id}/tracks/{pista}` | Renombra una pista (`label`; vacío = nombre de su tipo) |
| POST | `/youtube/inspect` | Lee un enlace de YouTube SIN descargar: video y/o lista (título, canal, duración, miniatura y si ya lo tienes) |
| POST | `/youtube/import` | Crea una canción por video elegido y la encola en `descargas` (`mode`, `chords` y `folder_id`, como la subida) |
| POST | `/songs/{id}/download/cancel` · `/retry` | Cancelar (detiene el proceso real) o reintentar una descarga |
| GET · POST | `/youtube/version` · `/youtube/update` | Versión de yt-dlp y Deno · actualizar (`youtube:actualizar`) |
| GET/POST | `/folders` | Árbol de carpetas con contadores / crear («Nueva carpeta» por defecto) |
| PATCH | `/folders/{id}` | Nombre, color o nota |
| POST | `/folders/{id}/move` | Meter en otra carpeta (`parent_id`) y/o reordenar (`position`). Rechaza ciclos, un 4.º nivel y carpetas ajenas |
| DELETE | `/folders/{id}` | Borra la carpeta; sus canciones y subcarpetas pasan a la superior |
| POST | `/folders/{id}/restore` | Deshacer el borrado de una carpeta, devolviéndole sus canciones y subcarpetas |
| POST | `/songs/{id}/separate` | Separa una canción subida con «Solo subir» (o reintenta una separación fallida o cancelada) |
| POST | `/songs/chords/analyze-missing` | Encola los acordes de todas las canciones del usuario que no los tienen |
| POST | `/songs/{id}/chords/cancel` | Cancela el análisis de acordes (detiene el motor real) |
| GET · POST | `/songs/{id}/guitars` | Estado de la división de la guitarra · encolarla (`mode` = `becruily`, `htdemucs` o `paneo`; vacío = preferencia). 422 si la canción no está separada, ya no tiene pista de guitarra o ya se está dividiendo |
| POST | `/songs/{id}/guitars/cancel` | Cancela la división de la guitarra (detiene el proceso real; la guitarra entera se queda) |
| PATCH | `/settings/preferences/upload` | Interruptor general de acordes (`chords_auto`) y modo de subida recordado (`upload_mode`, null = preguntar) |
| GET | `/songs/status` | Estado en vivo de las canciones del usuario |
| GET | `/songs/{id}/log` | Log de audio-separator (solo el dueño) |
| POST | `/songs/{id}/retry` | Vuelve a encolar una canción con error o cancelada (solo el dueño) |
| POST | `/songs/{id}/cancel` | Cancela una canción en cola o separándose: detiene el proceso real y borra lo hecho (solo el dueño) |
| GET | `/songs/{id}` | Mezclador (solo el dueño). Sin separar: solo la pista Original. Separada: sus pistas, más la Original oculta |
| GET | `/songs/{id}/tracks/{pista}/audio` | Archivo de la pista, con Range |
| PUT | `/songs/{id}/mixer` | Guardado automático del mezclador |
| POST | `/songs/{id}/exports` | Exportar mezcla: recibe el WAV renderizado en el navegador y lo codifica con FFmpeg |
| GET · DELETE | `/songs/{id}/exports/{archivo}/download` · `/songs/{id}/exports/{archivo}` | Descargar de nuevo («Nombre.ext») · borrar un archivo exportado |
| POST · PATCH · DELETE | `/songs/{id}/mixes` · `/songs/{id}/mixes/{mezcla}` | Guardar, renombrar o borrar una mezcla guardada |
| PATCH | `/songs/{id}` | Renombrar (solo el dueño) |
| DELETE | `/songs/{id}` | Borrar canción, pistas, ajustes, silencios y archivos (solo el dueño; no mientras se procesa) |
| GET | `/songs/{id}/tracks/{pista}/audio?download=1` | Descarga la pista como "Título - Pista.flac" |
| GET | `/songs/{id}/chords` | Estado del análisis y acordes guardados (solo el dueño) |
| POST | `/songs/{id}/chords/analyze` | Volver a analizar (409 si ya está en marcha) |
| PATCH | `/songs/{id}/chords/{acorde}` | Corregir un acorde a mano: queda `edited` (solo el dueño) |
| GET | `/dashboard` | Panel con resumen |
| GET/PUT | `/settings/preferences` | Preferencias del usuario |
| PATCH | `/settings/preferences/sort` | Orden de la lista (desde la página Canciones) |

## Tests

- `php artisan test`: 162 tests. Usan SQLite en memoria, un disco `audio` falso (`Storage::fake` en `tests/TestCase.php`), cola `sync` con `SEPARATOR_BIN` en una ruta inexistente y `SEPARATOR_AUTO_DOWNLOAD=false`, `CHORDS_PYTHON` apuntando a una ruta inexistente y `withoutVite()`.
- El job de acordes se prueba con un **motor falso en PHP** (`tests/Fixtures/fake_chords_*.php`) que imprime los mismos eventos JSON. La guitarra solista / rítmica, con `tests/Fixtures/fake_guitars.php` (escribe las dos pistas o falla si la entrada contiene «FALLA»; «COLGADO» se queda quieto y «MUCHA_SALIDA» escribe 16 MB). `fake_separator_hang.php` y `fake_separator_flood.php` (24 MB por las dos salidas) prueban los cuelgues y las tuberías (`HungJobsTest`); `QueueRecoveryTest` prueba la recuperación.
- `npm run test:js`: 30 tests de vitest. `export.test.ts`: qué entra en la mezcla exportada, volúmenes, silencios, nombres, anti-saturación, el WAV y cuándo actúa el limitador. `limiter.test.ts`: deslizador de refuerzo, compresor, pico real (casos 15-19 de EBU Tech 3341) y limitador.
- Python (con el Python del separador): `python -m unittest discover -s tools/separador/tests`. 27 tests: los modelos de guitarra cargan completos con la audio-separator instalada (se saltan si no están descargados) y la sonoridad, el pico real y el limitador contra las señales de EBU Tech 3341. Si pyloudnorm está instalado, compara también con él.
- **Nunca** tocan la base `audio`, los archivos reales, el audio-separator ni el motor de acordes real.

## Autenticación

- Starter kit de React con sesiones de Laravel (tabla `sessions`).
- "Recordarme" guarda la cookie `remember_web_…` (unos 13 meses), así la sesión sigue aunque se cierre el navegador.
- El **registro público está desactivado**: no hay rutas `/register`. Los usuarios se crean con `php artisan usuario:crear`.
- Recuperar contraseña: correo en español (`AppServiceProvider`). Con `MAIL_MAILER=log`, el enlace se escribe en `storage/logs/laravel.log` en lugar de enviarse.

## Configuración (`config/audio.php` ← `.env`)

| Variable | Uso |
|---|---|
| `AUDIO_STORAGE_PATH` | Carpeta base de los audios |
| `AUDIO_MAX_UPLOAD_MB` | Tamaño máximo por archivo (250). Debe ser menor que `upload_max_filesize` de PHP (256M) |
| `SEPARATOR_BIN` | Ruta a `audio-separator.exe` (vacía = `tools/separador/.venv/Scripts/audio-separator.exe`) |
| `SEPARATOR_MODELS_DIR` | Carpeta de modelos, `--model_file_dir` (vacía = `tools/separador/modelos`) |
| `SEPARATOR_AUTO_DOWNLOAD` | Descargar un modelo que falta al usarlo (vacía = solo si la carpeta de modelos está dentro del proyecto) |
| `SEPARATOR_MODEL` | Modelo por defecto (`htdemucs_6s.yaml`) |
| `SEPARATOR_OUTPUT_FORMAT` | Formato final de las pistas: `FLAC` = FLAC de 16 bits (`StemEncoder`); `WAV` = el WAV de trabajo tal cual |
| `SEPARATOR_TIMEOUT` | Segundos máximos por canción (3600) |
| `SEPARATOR_STALL_TIMEOUT` | Segundos sin salida nueva para dar la separación por colgada (180) |
| `GPU_RETRY_WAIT` | Sin memoria (GPU o RAM): segundos de espera antes del único reintento de la separación o de la guitarra (5; `App\Services\GpuMemory`) |
| `GUITARS_PYTHON` | Python de `guitarras.py` (vacía = el `python.exe` junto a `SEPARATOR_BIN`) |
| `GUITARS_MODELS_DIR` / `GUITARS_AUTO_DOWNLOAD` | Modelos de becruily y listra92 (vacía = `tools/separador/modelos`) y si se descargan solos (vacía = solo dentro del proyecto) |
| `GUITARS_OVERLAP` | Solapes por trozo: 4 (calidad) o 2 (la mitad de tiempo) |
| `GUITARS_TIMEOUT` / `GUITARS_STALL_TIMEOUT` | Segundos máximos / sin salida nueva (1800 / 300) |
| `CHORDS_STALL_TIMEOUT` | Lo mismo para el análisis de acordes (120) |
| `CHORDS_PYTHON` | Python del motor de acordes. Vacío = `tools/acordes/.venv/Scripts/python.exe` |
| `CHORDS_SCRIPT` | Script del motor. Vacío = `tools/acordes/acordes.py` |
| `CHORDS_MODELS_DIR` | Carpeta de los pesos. Vacío = `tools/acordes/modelos` |
| `CHORDS_MODEL` | `btc-large` (vocabulario grande, por defecto) o `btc-majmin` (solo mayor/menor) |
| `CHORDS_TIMEOUT` | Segundos máximos de análisis por canción (900) |
