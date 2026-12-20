# Decisiones técnicas

Registro de las decisiones tomadas en el proyecto y el motivo de cada una. Las más recientes van al final de cada sección.

## Limpieza (Paso A)

| # | Decisión | Por qué |
|---|---|---|
| L1 | Mantener el starter kit oficial **React + Inertia + TypeScript** en lugar de instalar Breeze con Blade | La autenticación ya existía y funcionaba con "Recordarme". Un segundo kit duplicaría el login. Confirmado por el usuario |
| L2 | Borrar con `git rm` | El borrado queda en el historial de git y se puede recuperar |
| L3 | Los restos de la app vieja que **no estaban en git** (`public/uploads`, `public/resource`, `public/imageusers`, `public/attachments`, `public/assets/…/NuGet.exe`, `certs/`) **no se borran**: se dejan en disco, ignorados por git, a la espera de moverlos a `D:\backups` | Son archivos que solo existen en este PC. Borrarlos sería irreversible. Ver "Problemas conocidos" en `PROGRESO.md` |
| L4 | Se quita también `laravel/sanctum` | Solo daba servicio a la API de la app de citas. El login web usa sesiones normales |
| L5 | Se elimina la notificación propia de "recuperar contraseña" y se personaliza la estándar con `ResetPassword::toMailUsing()` en `AppServiceProvider` | Se mantiene el texto en español y la notificación sigue siendo la oficial de Laravel, que es la que comprueban los tests |
| L6 | La tabla `users` vuelve a la estándar (`name`, `email`, `password`) | La tabla vieja tenía `firstname`/`lastname`/`names`, pero la página de perfil usaba `name`: estaba rota |
| L7 | `/` redirige a `/dashboard`, que pide login. Se elimina la página `welcome` | Es una app privada: no necesita portada pública |
| L8 | El menú vive en un solo archivo (`resources/js/lib/navigation.ts`) | La barra lateral y el menú móvil comparten la lista, y añadir una sección se hace en un solo sitio |
| L9 | Se ejecuta `composer update` (sin salir de Laravel 12) y `npm audit fix` | El lock heredado tenía 62 avisos de seguridad en Composer y 23 en npm. Ahora hay 0 en ambos. Laravel pasa de 12.17 a 12.74 |
| L10 | La base `audio` se crea con `CREATE DATABASE IF NOT EXISTS` y se ejecuta `migrate` (no `migrate:fresh`) | La base no existía. `migrate` sobre una base vacía da el mismo resultado sin borrar nada |
| L11 | `php.ini` de Herd: `upload_max_filesize=256M`, `post_max_size=260M`. Copia del original en `php.ini.bak-acr` | Con 2M/8M no se podía subir casi ninguna canción. El POST lleva un poco más que el archivo (cabeceras y campos), por eso 260M |
| L12 | Se quitan los workflows de GitHub (`.github/`) | Decisión del usuario |
| L13 | Logo: el genérico del starter kit de Laravel, con el texto "ACR Audio" | Decisión del usuario: sin logos de la app de citas |
| L14 | `SESSION_DOMAIN=null` en el `.env` (antes `citas_websocket.test`) | Con el dominio viejo, el navegador rechazaba las cookies en `acr_audio.test` y **el login no funcionaba**. Se descubrió al probar el login real |

## Fase 1 — Usuario, base de datos y configuración

| # | Decisión | Por qué |
|---|---|---|
| F1.1 | Tablas en inglés (`songs`, `tracks`, `track_settings`, `scheduled_silences`, `user_preferences`), interfaz en español | Es la convención de Laravel (modelos y relaciones automáticas). La equivalencia está en `ARQUITECTURA.md` |
| F1.2 | `track_settings` en una tabla aparte, 1 a 1 con `tracks`, con valores por defecto si no existe la fila | Lo pidió el usuario. Además, una pista recién separada no necesita fila hasta que se toca el mezclador |
| F1.3 | Tiempos de silencios como `decimal(10,3)` (milisegundos) | Precisión suficiente y sin errores de redondeo de `float` al comparar |
| F1.4 | Preferencias de usuario: volumen general, modelo de separación, orden de la lista y atajos de teclado | Son los ajustes que el usuario cambia y espera que se recuerden. El tema claro u oscuro ya lo guarda el starter kit en una cookie |
| F1.5 | `separation_model` solo acepta modelos de la lista de `config/audio.php`. Si es desconocido, se usa el del `.env` | Evita pasar a audio-separator un valor arbitrario |
| F1.6 | Disco `audio` propio, privado (`serve => false`) y con `throw => true` | Que nunca se publique por URL y que los errores de disco no pasen desapercibidos |
| F1.7 | `AUDIO_STORAGE_PATH` vacío = `storage/app/private/audio`; admite ruta absoluta o relativa | Funciona sin configurar nada y permite mover los audios a otro disco |
| F1.8 | Rutas de Windows en el `.env` entre **comillas simples** | Entre comillas dobles, phpdotenv interpreta `\U`, `\D`… como secuencias de escape y falla |
| F1.9 | `usuario:crear`: contraseña mínima de 12 caracteres con letras y números. `--generar` crea 20 caracteres sin símbolos | Segura y fácil de copiar. Se muestra una sola vez y no se guarda en ningún archivo |
| F1.10 | Registro desactivado quitando rutas, controlador y página. Hay tests que comprueban que `/register` da 404 | Una ruta sin uso es superficie de ataque; mejor que no exista |
| F1.11 | Mensajes de Laravel en español creando `lang/es/` a mano (`APP_LOCALE=es`) | Sin paquetes de terceros: el usuario pidió solo fuentes oficiales |
| F1.12 | `.gitignore`: carpeta de audios, cualquier extensión de audio en minúsculas o mayúsculas y `.env.*` salvo `.env.example` | Doble protección para que ningún audio ni secreto llegue a GitHub |

## Fase 2 — Subida y lista

| # | Decisión | Por qué |
|---|---|---|
| F2.1 | La interfaz sube **un archivo por petición**, en secuencia, con axios y `onUploadProgress` | Permite una barra de progreso real por archivo y que un error en uno no afecte a los demás. Además nunca se acercan al límite de `post_max_size` varios archivos juntos |
| F2.2 | Validación doble: en el navegador (extensión y tamaño, para avisar al instante) y en el servidor (`StoreSongRequest`: extensión + tipo MIME **real** detectado por PHP + tamaño) | La del navegador es solo comodidad; la del servidor es la que protege. Un `.txt` renombrado a `.mp3` se rechaza |
| F2.3 | Lista de tipos MIME amplia (por ejemplo `video/mp4` para m4a y `application/ogg` para ogg) | PHP (fileinfo) detecta así algunos archivos válidos. Sin ellos se rechazarían audios correctos |
| F2.4 | Archivo guardado como `{user_id}/{song_id}/original.{ext}`, dentro de una transacción con la fila de la canción | Ruta sin texto del usuario. Si falla el guardado del archivo, no queda una canción sin archivo |
| F2.5 | Título = nombre del archivo sin extensión, con `_` convertido en espacio y sin caracteres de control. Máximo 200 | Un nombre legible sin pedir nada extra. Se puede renombrar en la Fase 5 |
| F2.6 | `SongPolicy` (autodetectada por Laravel). Las listas siempre se filtran con `Song::ownedBy($user)` | Doble barrera: las consultas solo traen lo propio y cada acción sobre una canción concreta pasa por la policy |
| F2.7 | `SongResource` no expone rutas de archivo ni el log | La interfaz no necesita saber dónde están los archivos |
| F2.8 | nginx de Herd: `client_max_body_size` de **128M → 260M** en `C:\Users\USER\.config\herd\config\nginx\herd.conf` (copia en `herd.conf.bak-acr`) | Aunque PHP aceptaba 256M, nginx cortaba en 128M con un error 413. Se descubrió al subir un WAV de 198 MB |
| F2.9 | Orden de la lista según la preferencia `songs_sort` (recientes, título o estado) con `CASE` en SQL | `CASE` funciona igual en MySQL y en SQLite (tests) |

## Fase 3 — Separación en cola

| # | Decisión | Por qué |
|---|---|---|
| F3.1 | Job `SeparateSong` en la cola `separation` (driver `database`) con **un solo worker** (`iniciar.bat`) | Una separación a la vez: la GPU no se reparte entre dos canciones |
| F3.2 | Además, middleware `WithoutOverlapping('audio-separator')` con reintentos ilimitados solo para esperar turno (`tries = 0`) y `maxExceptions = 1` | Si alguien abre dos `iniciar.bat`, el segundo espera en vez de separar a la vez. Un error real no se reintenta: se marca como fallido |
| F3.3 | Ejecución con **Symfony Process** pasando los argumentos como lista (sin shell) | Sin riesgo de inyección de comandos; las rutas las construye la app |
| F3.4 | El límite de tiempo lo impone Symfony Process (`SEPARATOR_TIMEOUT`, 3600 s) | En Windows PHP no tiene `pcntl`, así que el worker no puede cortar trabajos por tiempo |
| F3.5 | `retry_after` de la cola = `SEPARATOR_TIMEOUT + 300` por defecto | Si fuera menor (90 s por defecto), Laravel daría la separación por perdida y la repetiría mientras sigue en marcha |
| F3.6 | `--custom_output_names` para obtener `vocals.flac`, `drums.flac`…, con respaldo que reconoce `…_(Vocals)_….flac` | Nombres fijos del servidor, independientes del nombre del archivo subido |
| F3.7 | Se separa en `{canción}/work/` y solo al terminar bien se mueven las pistas a `stems/` dentro de una transacción | Un fallo a medias no deja pistas incompletas ni filas huérfanas |
| F3.8 | **Solo modelos ya descargados** en `SEPARATOR_MODELS_DIR` | Con un modelo ausente, audio-separator lo descargaría **dentro de la carpeta del separador**, que no se debe modificar |
| F3.9 | Log completo en `songs.log` (sin colores de consola, sin repintados de barras y en UTF-8 válido) y resumen en `songs.error` (la última línea con "error/exception…") | El usuario ve un mensaje corto y puede abrir el log entero desde la interfaz |
| F3.10 | Progreso (%) leído de las barras de tqdm y guardado en caché, **solo ascendente** | demucs hace 2 pasadas, cada una con su barra de 0 a 100. Sin esto el % saltaba hacia atrás |
| F3.11 | Estado en vivo por **polling** a `/songs/status` cada 2,5 s, solo mientras haya canciones en cola o procesando | Elegido por el usuario: sin websockets ni procesos extra. Si no hay nada activo, no se hacen peticiones |
| F3.12 | Aviso "¿Está abierta la ventana de iniciar.bat?" si una canción lleva más de 20 s en cola y no se procesa ninguna | Es el error más probable de un usuario principiante |
| F3.13 | Botón **Reintentar** para canciones con error | Si el fallo fue pasajero (por ejemplo la GPU ocupada), no hace falta volver a subir el archivo |
| F3.14 | Duración con `ffprobe` (viene con ffmpeg) | Dato fiable sin decodificar el audio en PHP |
| F3.15 | `phpunit.xml` vacía `SEPARATOR_BIN`/`SEPARATOR_MODELS_DIR` y los tests de subida usan `Queue::fake()` | En un primer intento, un test ejecutó el audio-separator real (54 s). Los tests no deben tocar el motor real nunca |
| F3.16 | `*.bat` con saltos de línea CRLF (`.gitattributes`) | `cmd.exe` falla con etiquetas y `goto` en archivos con LF |

## Fase 4 — Mezclador

| # | Decisión | Por qué |
|---|---|---|
| F4.1 | Página React (`songs/mixer.tsx`) con la lógica de audio de `referencias/mezclador.html` movida a una clase (`lib/mixer/engine.ts`) | Se conserva lo que ya funcionaba (sincronía con un AudioContext, rampas de ganancia para los silencios y envolvente de la onda) y React solo dibuja la interfaz |
| F4.2 | Cabezales, reloj y "en silencio" se actualizan **fuera de React** (refs + `requestAnimationFrame`) | Re-renderizar 6 pistas 60 veces por segundo sería innecesario y menos fluido |
| F4.3 | Las pistas se descargan con `fetch` (2 a la vez, con % de progreso) y se decodifican con `decodeAudioData` | Web Audio necesita el audio completo en memoria para la reproducción sincronizada y para dibujar la onda |
| F4.4 | La ruta de audio usa `BinaryFileResponse` (`response()->file`) | Atiende `Range` (206 Partial Content) sin cargar el archivo en memoria de PHP. Protegida por login y policy, con `scopeBindings` (la pista debe ser de esa canción) |
| F4.5 | Guardado automático del **estado completo** (volumen general + ajustes de cada pista + lista de silencios) con un único `PUT /songs/{id}/mixer`, 0,7 s después del último cambio | Más simple y robusto que una petición por acción: es idempotente, sin problemas de orden y una sola transacción. Varios cambios seguidos = una sola petición |
| F4.6 | Nunca dos guardados a la vez; si hay cambios durante uno, se envía otro al terminar. Al cerrar la pestaña o salir del mezclador se envía lo pendiente con `fetch keepalive` | No se pierden cambios hechos justo antes de salir |
| F4.7 | Indicador visible: "Cambios sin guardar… / Guardando… / Guardado / No se pudo guardar + Reintentar" | El usuario pidió guardado sin botón; el indicador le da confianza de que funciona |
| F4.8 | Validación del guardado: las pistas deben ser de la canción; volumen 0–1; silencios dentro de la duración (+1 s de margen) y de al menos 0,05 s; máximo 500 | Nadie puede escribir ajustes en pistas ajenas ni guardar datos absurdos |
| F4.9 | El volumen general se guarda en las **preferencias del usuario** (común a todas sus canciones) | Es un ajuste de escucha personal, no de una canción |
| F4.10 | "Quitar todos los silencios" pide confirmación con un diálogo (`ConfirmDialog`, reutilizable) | Es una acción que borra varios datos de golpe |
| F4.11 | Atajos de teclado (Espacio, 1–9, Inicio) desactivables en preferencias | Igual que el HTML original; se ignoran mientras se escribe en un campo |
| F4.12 | Colores del mezclador como variables CSS `--mx-*` con variante oscura | Mismo aspecto que el HTML original, integrado con el tema claro u oscuro de la app |
| F4.13 | Los tests llaman a `withoutVite()` | No dependen de haber compilado el frontend |
| F4.14 | ESLint ignora `separador/`, `referencias/` y `storage/` | `npm run lint` (`eslint . --fix`) revisaba el JavaScript del entorno de Python dentro de `separador/.venv` |

## Fase 5 — Gestión y mejoras

| # | Decisión | Por qué |
|---|---|---|
| F5.1 | Búsqueda **en el navegador**, instantánea, por título, nombre del archivo y estado, sin distinguir tildes ni mayúsculas | Para una biblioteca personal es más rápida y simple que buscar en el servidor. "corazon" encuentra "Corazón" |
| F5.2 | El orden de la lista se elige en la propia página y se guarda en las preferencias (`PATCH /settings/preferences/sort`) | El usuario no tiene que ir a Configuración para cambiarlo y se recuerda la próxima vez |
| F5.3 | Renombrar solo cambia `songs.title` (sin caracteres de control y no vacío) | Los archivos tienen nombres fijos del servidor: renombrar nunca toca el disco |
| F5.4 | Borrar pide confirmación (diálogo) y borra filas (cascada) **y** la carpeta `{usuario}/{canción}` | Pedido por el usuario. No quedan archivos huérfanos |
| F5.5 | No se puede borrar una canción mientras se **está separando** (409). Sí mientras está en cola | Borrar en mitad del proceso dejaría a audio-separator escribiendo en una carpeta inexistente. Una en cola se descarta sola (`deleteWhenMissingModels`) |
| F5.6 | Al borrar la **cuenta** se borra también `audio/{user_id}` (evento `User::deleting`) | La cascada de la BD no borra archivos |
| F5.7 | Página **Preferencias**: modelo de separación (solo modelos descargados), orden de la lista, atajos de teclado y volumen general | Completa el requisito de "preferencias por usuario" con algo que se pueda cambiar desde la interfaz |
| F5.8 | **Descargar pistas** desde el mezclador (`?download=1`) con nombre "Título - Pista.flac". El título se sanea para Windows y solo va en la cabecera `Content-Disposition` | Mejora útil: llevar una pista a otro programa. El texto del usuario nunca forma parte de una ruta |
| F5.9 | **Panel** con totales por estado, minutos separados, espacio ocupado y últimas canciones | Que la página de inicio tras el login sea útil |
| F5.10 | **Todos los tests usan un disco `audio` falso** (`Storage::fake` en `tests/TestCase.php`) y `phpunit.xml` apunta `AUDIO_STORAGE_PATH` a una carpeta de pruebas | **Incidente:** al añadir F5.6, tests que borran un usuario de prueba (id 1) borraron la carpeta **real** `audio/1`. Se perdieron los archivos derivados de la canción de prueba (no los originales de `D:\Pistas`). Se restauraron volviendo a separar la copia. Ahora hay dos barreras, comprobadas con un archivo testigo |

## Fase 6 — Reconocedor de acordes

### Comparación de motores (27/11/2026)

Se probaron dos reconocedores de acordes con IA sobre la mezcla **Guitarra + Bajo + Piano + Otros** (sin Batería ni Voz) de 4 canciones ya separadas con `htdemucs_6s`. Dos son canciones con acordes conocidos, separadas a partir de **copias** de `D:\Pistas`.

**Medida:** "En la tonalidad" es el % del tiempo con acorde (sin contar *N*) cuya tríada pertenece a los acordes esperados de la canción. Es una medida aproximada: no había anotaciones oficiales para estas grabaciones.

| Canción (acordes esperados) | BTC vocabulario grande | BTC mayor/menor | madmom CNN+CRF | madmom DeepChroma+CRF |
|---|---|---|---|---|
| Zombie (Em C G D) | **100 %** · E menor · Em, Em7, C, G, Gmaj7, D | 98,4 % · E menor | 97,7 % · aparecen Bm, F#, A, E (no están) | 75,0 % |
| Hotel California (Bm F#7 A E7 G D Em) | **100 %** · B menor · **F#7 y E7** detectados | 100 % · B menor | 99,5 % · aparecen Am, F#m | 100 % |
| Balada en A menor / C mayor | **100 %** · A menor | 100 % · A menor | 100 % | 100 % |
| Metal 80s en B menor (power chords) | **83,7 %** · B menor | 75,4 % · D mayor ✗ | 75,1 % | 74,4 % |
| Tiempo de análisis (canción de 4–5 min) | **2,6–3,4 s (GPU)** | 2,3–2,9 s (GPU) | 40–60 s (CPU) | 0,2 s (CPU) |

Acuerdo entre BTC (vocabulario grande) y madmom CNN, reduciendo a tríadas: 79 % (Zombie), 92 % (Hotel California), 93 % (balada) y 72 % (metal). Coinciden en lo principal y difieren en los pasajes ambiguos.

| | BTC (jayg996/BTC-ISMIR19) | madmom (CPJKU/madmom) |
|---|---|---|
| Licencia del código | MIT | BSD |
| Licencia de los modelos | MIT (en el mismo repositorio) | **CC BY-NC-SA 4.0**: solo uso no comercial |
| Vocabulario | **170 clases**: mayor, menor, 7, maj7, m7, dim, dim7, m7b5, aug, sus2, sus4, 6, m6 y m(maj7) | Solo **mayor/menor** (24 + N) |
| GPU | **Sí** (PyTorch) | No (numpy en CPU) |
| Instalación en Windows con Python 3.12 | Funciona con 3 cambios menores (`np.float`, `yaml.load` y carga segura de los pesos) | **No se instala**: no hay paquete precompilado y su código Cython necesita el compilador de Visual Studio, que no está instalado. Se evaluó importándolo sin sus 3 módulos compilados, que no se usan para acordes |
| Antigüedad | 2019 | Última versión publicada: 2018. El código de git está actualizado, pero sin versión publicada |

| # | Decisión | Por qué |
|---|---|---|
| F6.1 | Motor elegido: **BTC con vocabulario grande** (`btc_model_large_voca.pt`) | Fue el mejor en las 4 canciones, detecta séptimas, sus y dim (pedido: "A7, Dmaj7, Bdim, Bsus4"), usa la GPU, tiene licencia MIT para código y pesos, y se instala sin compilador. madmom solo distingue mayor/menor, no se instala en Windows sin Visual Studio, su modelo bueno (CNN) tarda unos 50 s en CPU y sus pesos son de uso no comercial |
| F6.2 | El motor vive en `tools/acordes/` con **su propio `.venv`** (Python 3.12, torch 2.11.0+cu128). El código de BTC se **copió adaptado** (solo inferencia) a `tools/acordes/btc/` con su LICENSE | No depende de nada de la carpeta del separador. El repositorio original es de 2019 (numpy < 1.24, `yaml.load` sin Loader): se quitó lo que solo sirve para entrenar y se adaptó a las versiones actuales sin cambiar los nombres de las capas, así los pesos oficiales cargan tal cual |
| F6.3 | Los pesos (`*.pt`, 12 MB cada uno) **no se suben a git**. Los descarga `descargar_modelos.py` del repositorio oficial y comprueba su huella SHA-256. Se cargan con `torch.load(weights_only=True)` permitiendo solo los escalares de numpy | Regla del proyecto: nada de modelos en git. La huella detecta descargas corruptas o alteradas. `weights_only` impide que un archivo de pesos ejecute código |
| F6.4 | Análisis **por ventanas de 10 s que avanzan de 2,5 s en 2,5 s**. Cada instante lo ven 4 ventanas y se promedian sus probabilidades, con más peso al centro de cada ventana. La CQT se calcula ventana a ventana, igual que en el entrenamiento | El script original cortaba en trozos de 10 s sin solapar y fallaba en los bordes. Así no se cortan acordes y cada ventana se parece a lo que el modelo vio al entrenar |
| F6.5 | **Entrega progresiva:** cada bloque son 4 ventanas (unos 10 s nuevos) procesadas juntas en la GPU. Lo que ya no va a recibir más ventanas se entrega enseguida, salvo los últimos 2 s, que pueden cambiar | Cumple "va entregando los acordes a medida que los detecta" sin entregar nada que luego cambie. Cada acorde se envía una sola vez |
| F6.6 | Suavizado de ±2 cuadros (±0,19 s), unión de acordes iguales seguidos y absorción de los de menos de 0,45 s | Evita parpadeos de acordes de una décima de segundo, que no sirven para tocar |
| F6.7 | Notación de guitarrista: `C, C#, D, Eb, E, F, F#, G, Ab, A, Bb, B` + sufijos `m, 7, maj7, m7, dim, dim7, m7b5, aug, sus2, sus4, 6, m6, m(maj7)`. `N` = sin acorde (también la clase "desconocido" de BTC) | Es como lo escribe un guitarrista: F#m7, Bb, Eb. Se usan bemoles en Eb, Ab y Bb porque es lo habitual |
| F6.8 | **Tonalidad:** para cada una de las 24 tonalidades se suma el tiempo de los acordes que le pertenecen; en menor se aceptan v y V. Se añade un poco de Krumhansl-Kessler sobre el croma de la mezcla y un bonus por el tiempo que suena la tónica y por empezar o terminar en ella | Solo con el croma, Krumhansl-Kessler confundía E menor y C mayor en la balada. Con los acordes, la balada da A menor, Zombie E menor y Hotel California B menor. Se re-estima en cada bloque, así aparece pronto |
| F6.9 | Una canción de 4–5 minutos se analiza en **unos 3 s en la GPU, unos 6 s en total** (la carga de torch y librosa tarda unos 3 s) | La CQT de las ventanas de cada bloque se calcula en una sola llamada. Antes tardaba 18 s por reconstruir los filtros en cada ventana |

### Laravel: cola, base de datos y job

| # | Decisión | Por qué |
|---|---|---|
| F6.10 | Cola propia **`acordes`** con su propio worker. Al terminar una separación, `SeparateSong` llama a `Song::queueChordAnalysis()` | Así una canción se analiza mientras la siguiente se separa: las dos colas avanzan en paralelo. El análisis usa poca GPU (unos 300 MB), así que convive con la separación |
| F6.11 | `WithoutOverlapping('chord-engine')` en `AnalyzeChords` | Aunque alguien abra dos ventanas de acordes, nunca hay dos análisis a la vez |
| F6.12 | El job lee la salida del motor **en vivo** (callback de Symfony Process). Junta los trozos de línea que llegan partidos y guarda cada acorde con un `INSERT` apenas llega | Es lo que permite ver los acordes aparecer mientras se analiza. Las líneas que no son JSON o tienen un tipo desconocido se ignoran |
| F6.13 | El progreso se escribe en `songs.chords_progress` como mucho 2 veces por segundo, y la tonalidad solo cuando cambia | La interfaz consulta cada 2 s: escribir más a menudo solo cargaría la BD |
| F6.14 | **Volver a analizar** borra los acordes automáticos y **conserva los editados** (`chords.edited = true`). Los nuevos se recortan para no pisar ningún tramo editado (`Chord::freeRanges`) | Pedido: "las correcciones NO se pierden si vuelvo a analizar". Recortar evita dos acordes en el mismo momento |
| F6.15 | Corregir un acorde cambia solo su **nombre**, no sus tiempos. Se valida con una expresión de notación de guitarrista: raíz con #/b, tipos habituales y bajo opcional (`C/G`), o `N` | Es la corrección más útil y la más simple de usar. La validación impide guardar texto arbitrario |
| F6.16 | Estado del análisis en columnas de `songs`: `chords_status`, `chords_progress`, `chords_model`, `chords_key`, `chords_error`, `chords_started_at` y `chords_finished_at`. `chords_status = null` significa que nunca se analizó | Pedido explícito: estado, porcentaje, modelo, tonalidad y error. Con `null` el comando `acordes:analizar` sabe qué canciones antiguas faltan |
| F6.17 | Al abrir el mezclador, los acordes y la tonalidad van **en las props de Inertia**, leídos de la BD | Salen al instante y no se vuelve a analizar nada. Solo se consulta `GET /songs/{id}/chords` mientras el análisis está en marcha |
| F6.18 | No se puede borrar una canción mientras se **analizan** sus acordes (409). Si aun así desaparece, el job lo detecta y detiene el motor | El análisis dura unos 6 s; esperar es más simple y seguro que borrar con el motor leyendo los archivos |
| F6.19 | Rutas del motor en el `.env` (`CHORDS_PYTHON`, `CHORDS_SCRIPT`, `CHORDS_MODELS_DIR`, `CHORDS_MODEL`, `CHORDS_TIMEOUT`). Si están vacías, se usan las de `tools/acordes` del proyecto | Funciona sin configurar nada, y se puede mover el motor a otra carpeta |
| F6.20 | `iniciar.bat` abre **dos ventanas** con títulos claros ("1 SEPARACION de pistas" y "2 ACORDES"). Cada una se reinicia sola si su worker se cierra | Pedido explícito. Es el mismo archivo con un argumento interno, así no hay dos `.bat` que mantener |
| F6.21 | **Formas de onda precalculadas** en `tracks.peaks`: 4000 picos de 0 a 255 en base64 (unos 5,3 KB por pista). Las calcula `SeparateSong` con ffmpeg a 8 kHz, leyendo por trozos, en unos 0,6 s por pista. `php artisan ondas:calcular` hace lo mismo con las pistas antiguas | El mezclador dibuja las ondas en cuanto abre la página, antes de descargar el audio, y no recorre millones de muestras en el navegador. Si falta (null), el mezclador la calcula como antes |
| F6.22 | Los tests usan un **motor falso en PHP** (`tests/Fixtures/fake_chords_*.php`) que imprime los mismos eventos JSON, e incluye una línea partida en dos escrituras. `phpunit.xml` apunta `CHORDS_PYTHON` a una ruta inexistente | Se prueba el job de verdad (lectura en vivo, inserciones, recortes y errores) sin Python ni GPU, y ningún test puede lanzar el motor real |

### Interfaz del mezclador

| # | Decisión | Por qué |
|---|---|---|
| F6.23 | **Fila de acordes** alineada con la línea de tiempo (misma columna y ancho que las ondas), con el mismo cabezal. Cada acorde ocupa su tramo y muestra su nombre si cabe | Pedido explícito. Ver la estructura de la canción de un vistazo |
| F6.24 | **Vista ampliada** debajo: una tira de unos 20 s (48 px por segundo) que se desplaza con la reproducción, con el cabezal fijo en el centro y los nombres en grande | Mejora añadida. En una canción de 6 minutos con 150 acordes, cada uno mide unos 5 px en la fila completa y no se leen. La tira ampliada se mueve con `transform` en cada fotograma, sin re-renderizar React |
| F6.25 | **Indicador grande** en la barra fija de arriba: el acorde actual (grande, en el color de acento) y, más pequeño, el siguiente acorde real (se salta los "sin acorde") | Pedido. Va en la barra fija para que se vea aunque se baje en la página |
| F6.26 | El acorde actual se busca con **búsqueda binaria** y se resalta cambiando `data-current` en los elementos (fila, tira ampliada y hoja) **solo cuando cambia de acorde**. No pasa por React | En cada fotograma solo hay una búsqueda O(log n). Sigue el mismo enfoque que los cabezales (F4.2) |
| F6.27 | **Clic** en un acorde (fila, tira u hoja) salta a ese momento. **Doble clic o clic derecho** abre la ventana de corrección. Los editados llevan un punto azul y dicen "corregido a mano" | Pedido. El clic derecho no muestra el menú del navegador. Se aceptan raíces en minúscula ("f#m7" → "F#m7") |
| F6.28 | **Hoja de acordes** que se muestra u oculta con un botón. El estado se recuerda en `localStorage` (con try/catch), y el acorde actual se mantiene visible desplazando solo la hoja, nunca la página | Pedido. Recordar si estaba abierta es una comodidad personal, no un dato que haga falta guardar en la BD |
| F6.29 | **Consulta cada 2 s solo mientras el análisis está en cola o en marcha** (`useChords`). Al terminar deja de consultar. Al reabrir una canción ya analizada no se hace ninguna consulta: comprobado en Edge, 0 peticiones a `/chords` en 5 s | Pedido explícito: "deja de consultar cuando termina" y "salen de la base de datos al instante" |
| F6.30 | La parte **pendiente** se ve rayada con "Analizando… N %" desde el último acorde automático recibido. Los editados a mano no cuentan para ese frente. Si sigue "En cola" más de 8 s, se avisa: "¿Está abierta la ventana ACORDES de iniciar.bat?" | Pedido. El aviso es el mismo que en la lista de canciones para la separación |
| F6.31 | "Volver a analizar" pide **confirmación**: el diálogo explica que se reemplazan los automáticos y que los corregidos se conservan | Reemplaza datos; el usuario debe saber qué pasa con sus correcciones |
| F6.32 | **Ondas instantáneas:** si la pista trae `peaks`, la onda se dibuja al abrir (0,27 s en Edge), con "Cargando audio… N %" encima hasta que el audio esté listo. Mientras tanto no se puede hacer clic ni arrastrar | Antes los carriles estaban vacíos hasta descargar y decodificar todo (unos 3–4 s) |
| F6.33 | ESLint ignora `tools/` | `npm run lint` (`eslint . --fix`) revisaba y podía modificar el JavaScript de las librerías dentro de `tools/acordes/.venv` |

## Robustez de la cola (incidente del 27/11/2026)

| # | Decisión | Por qué |
|---|---|---|
| R1 | **Latido** (`songs.heartbeat_at`, `songs.chords_heartbeat_at`) cada 2 s mientras el job trabaja, y **vigilante** (`QueueWatchdog`) que da por muerto un trabajo sin latido durante 30 s | Un worker que muere (por ejemplo, al cerrar su ventana) no puede avisar de nada. Solo alguien de fuera puede notarlo, y el latido es la forma más simple de saber si sigue vivo |
| R2 | El vigilante lo ejecutan **los propios workers** (evento `Queue::looping`, como mucho cada 10 s) y las **consultas de estado** de la interfaz | No hay que abrir otra ventana ni un programador de tareas. Si muere el worker de separación, el de acordes lo detecta, y al revés |
| R3 | Al dar un trabajo por muerto: se termina el proceso si sigue vivo, se marca Error con un mensaje claro, se borra `work/`, se **libera el bloqueo** `WithoutOverlapping` y se **quita el job reservado** de la tabla `jobs` | Fueron justo las tres cosas que dejaron la cola parada 65 minutos en el incidente |
| R4 | Para terminar un proceso, se comprueba antes que **su línea de comandos contiene la carpeta de esa canción** (`{usuario}\{canción}\`). Después se usa `taskkill /F /T` (todo el árbol: cmd → audio-separator.exe → python.exe) | Un PID se puede reutilizar: nunca se mata otro programa por error. `/T` es necesario porque Symfony lanza el proceso dentro de un `cmd` |
| R5 | El job ya no usa `Process::run()` (espera a ciegas): usa `start()` y un bucle cada 0,25 s que lee la salida, escribe el latido, mira si la canción se canceló y detecta si está **colgado** (180 s sin salida nueva; configurable con `SEPARATOR_STALL_TIMEOUT`) | Así un proceso colgado se detiene y se marca solo. Una separación normal escribe progreso varias veces por segundo, así que 180 s sin salida es un cuelgue claro sin riesgo de cortar una canción lenta |
| R6 | **Cancelar** cambia el estado a `canceled`. El job lo nota en menos de 1 s, detiene el proceso real y borra lo hecho. La petición espera hasta 8 s la confirmación; si el worker no responde, hace la limpieza ella misma | Pedido: "que detenga el proceso real, no solo cambie el estado". Funciona también si el worker está muerto |
| R7 | Los cambios de estado que compiten (empezar, terminar, cancelar) se hacen con `UPDATE … WHERE status = …` | Si el usuario cancela justo cuando el job empieza o termina, no se pisan: una canción cancelada nunca pasa a "Lista" ni a "Procesando" |
| R8 | Borrar carpetas reintenta durante 5 s | En Windows, un proceso recién terminado tarda un momento en soltar sus archivos, y el primer borrado falla sin avisar (pasó en la prueba real) |

## Video de YouTube sincronizado (08/12/2026)

| # | Decisión | Por qué |
|---|---|---|
| V1 | Solo imagen, **H.264 en mp4** de hasta `YOUTUBE_VIDEO_QUALITY` px (720 por defecto; se redondea a 360/480/720/1080), como `video.mp4` en la carpeta de la canción | Lo reproduce cualquier navegador; el sonido ya lo da el mezclador |
| V2 | Trabajo aparte (`DownloadYoutubeVideo`) en la cola `descargas`, después del audio, con el mismo turno y la misma espera `YOUTUBE_DELAY` | Si el video falla, la canción no falla y la separación no espera al video |
| V3 | El **reloj del audio manda**: en cada fotograma se compara el video con `engine.now()` menos la latencia de salida; >50 ms se corrige con la velocidad (±10 %) hasta bajar de 15 ms; >0,5 s salta | Corregir con la velocidad no se nota; saltar en cada desfase pequeño daría tirones |
| V4 | El video se sirve con `BinaryFileResponse` (Range → 206) solo al dueño | Saltar a cualquier punto sin descargarlo entero |
| V5 | `youtube:videos --simular` pregunta el tamaño real a YouTube (el formato que se bajaría), una consulta por segundo; sin `--simular` encola | Saber el espacio antes de descargar |
| V6 | La recuperación al arrancar el worker vuelve a encolar un video interrumpido una vez; a la segunda queda con error | Igual que el resto de pasos |
| R9 | Mientras hay una **separación en marcha**, los acordes se analizan con la **CPU**, y si no, con la GPU | Medido: 5,0 s en CPU frente a 3,3 s en GPU para 5 minutos. Esperar a que no haya separaciones podría retrasar mucho los acordes con una cola larga. La CPU no quita GPU a la separación y apenas es más lenta |
| R10 | **Duplicados**: mismo `original_name` y mismo `original_size` del mismo usuario → 409 `{code: "duplicate"}`. La interfaz pregunta por ese archivo (*Omitir* / *Subir de todos modos*, que reenvía con `allow_duplicate=1`) y sigue con los demás | Comparar nombre y tamaño es instantáneo y basta para un descuido como el del incidente (dos copias de la misma canción). Calcular un hash exigiría leer los 250 MB antes de subir |
| R11 | `iniciar.bat` llama al worker con **`call php …`** | `php` de Herd es `php.bat`: sin `call`, al terminar el worker la ventana se cerraba en vez de reiniciarlo, porque un `.bat` que llama a otro sin `call` no vuelve |
| R12 | `phpunit.xml` usa `LOG_CHANNEL=null` | Los tests del vigilante escribían avisos en el `laravel.log` real |

## Servidor de desarrollo (incidente del 28/11/2026)

| # | Decisión | Por qué |
|---|---|---|
| D1 | `vite.config.ts` → `server.watch.ignored`: `separador/`, `tools/`, `storage/`, `vendor/`, `referencias/` y `docs/` | Vite vigila todo el proyecto salvo `node_modules` y `.git`. No respeta `.gitignore`. Los dos entornos de Python (unos 64 000 archivos) lo dejaban colgado (68 000 manejadores) y el login se quedaba cargando. Ninguna de esas carpetas contiene código de la web |
| D2 | Para uso diario, la web funciona con `npm run build`, **sin** `npm run dev`. Si queda un `public/hot` de un `npm run dev` cerrado o colgado, se borra | Mientras existe `public/hot`, Laravel carga el JavaScript desde el servidor de desarrollo. Si ese servidor no responde, la web no funciona aunque el backend esté bien |

## Subida flexible: separar es opcional (28/11/2026)

| # | Decisión | Por qué |
|---|---|---|
| S1 | `songs.status` sigue siendo el estado de la **separación**, con un valor nuevo: `none` (no solicitada). Los acordes van aparte en `chords_status` (null = no solicitados, `waiting`, `pending`, `processing`, `ready`, `failed`, `canceled`) | Son dos procesos independientes, como pedía el encargo. Renombrar `status` habría tocado medio proyecto sin aportar nada. Las canciones existentes ya están separadas y no hubo que cambiarlas |
| S2 | Nuevo estado de acordes **`waiting`**: pedidos para una canción que se está separando. No se encola ningún job: `SeparateSong` los lanza al terminar | Así los acordes usan las pistas separadas, como se pidió, sin un job dando vueltas mientras espera. Si la separación **falla**, se analizan con el original (siguen siendo útiles). Si el usuario la **cancela**, también se cancelan los acordes que esperaban |
| S3 | Cada canción tiene una **pista "Original"** (`tracks.stem = original`) que apunta al archivo subido (`Track::path()`). Se crea al subir; la migración la creó para las canciones existentes y `ondas:calcular` calculó sus ondas | El mezclador, el guardado automático (volumen, mute, solo, silencios), la descarga y la ruta con `Range` ya funcionaban por pista: sin código especial, una canción sin separar se mezcla igual que las demás. La separación conserva esta pista al reemplazar las suyas |
| S4 | En una canción separada, la Original va **oculta y sin descargar** hasta pulsar «Mostrar la pista original para comparar». Al ocultarla queda en silencio, sin tocar sus ajustes guardados | Pedido: «oculta por defecto». Así no se descargan ni decodifican 30–90 MB que normalmente no se usan. Si se muestra mientras suena, la reproducción se reanuda en el mismo punto para que entre sincronizada |
| S5 | `songs.chords_source` (`original` / `stems`) indica sobre qué se detectaron los acordes. «Mejorar acordes con pistas separadas» aparece si la canción está separada y sus acordes vienen del original | Es la condición exacta del encargo. Usa el mismo análisis que «Volver a analizar», que ya conserva las correcciones a mano (F6.14) |
| S6 | **Modal de subida** (`UploadChoiceDialog`): lista de archivos, dos botones grandes (un clic decide), interruptor «Detectar acordes» y casilla «Recordar». El foco empieza en la opción por defecto, así **Enter** la elige; **Esc** cancela (diálogo de Radix, con el foco atrapado dentro). La elección vale para todos los archivos de esa subida | Pedido. Con el foco inicial en la opción por defecto, Enter funciona sin manejar teclas a mano, y Tab/Shift+Tab recorren todo el diálogo |
| S7 | «Recordar y no volver a preguntar» guarda el modo en `user_preferences.upload_mode` y el valor del interruptor en `chords_auto`. `upload_mode = null` significa preguntar. En Configuración → Preferencias, «Al subir canciones: Preguntar cada vez / Separar siempre / Solo subir siempre» vuelve a activar el modal | El interruptor del modal se inicia con la preferencia general, así que recordar su valor es actualizar esa preferencia: una sola fuente de verdad, sin dos ajustes de acordes que se contradigan. Cuando la elección está recordada, bajo la zona de subida se explica qué se va a hacer y cómo cambiarlo |
| S8 | **Interruptor general** «Detectar acordes automáticamente en canciones nuevas» arriba en Canciones (`PATCH /settings/preferences/upload`) y también en Preferencias. Por defecto, **activado** | Mantiene el comportamiento anterior para quien no toque nada |
| S9 | `POST /songs` acepta `mode` (`separate`/`upload`) y `chords` (0/1). Si no vienen, usa lo recordado y la preferencia general | El servidor decide con los mismos datos que la interfaz, y la subida sigue funcionando sin modal |
| S10 | «Solo subir» calcula al subir la forma de onda y la duración del original (ffmpeg/ffprobe, alrededor de 1 s) | Si no, la lista mostraría «—» como duración y el mezclador tendría que calcular la onda en el navegador |
| S11 | Acciones por canción: menú ⋯ con «Separar pistas», «Detectar acordes» y «Mejorar acordes con pistas separadas», solo cuando aplican. En el mezclador, un aviso con «Separar pistas» / «Reintentar separación», y en la tarjeta de acordes «Detectar acordes», «Mejorar con pistas separadas» y «Cancelar». Si no hay acordes, la fila muestra «Detectar acordes» en vez de quedar vacía | Pedido. Mostrar solo las acciones posibles evita botones que fallarían |
| S12 | Botón «Detectar acordes en las que no tienen (N)»: encola las canciones del usuario sin acordes (nunca analizadas, con error o canceladas). Las que se están separando quedan en `waiting` | Pedido. Incluye las que fallaron porque, para el usuario, tampoco «tienen acordes» |
| S13 | **Cancelar acordes** (`POST /songs/{id}/chords/cancel`): el job lo nota en 1 s, detiene el motor y descarta los acordes a medias (nunca los editados). Si el worker no responde, la petición lo hace ella misma. El vigilante también cubre los acordes | Mismas garantías que la separación (R1–R7) |
| S14 | Etiquetas en cada fila: separación («Separada», «Original», «Separando 45 %», «En cola para separar», «Error al separar», «Separación cancelada») y acordes («Acordes · B menor», «Acordes tras separar», «Acordes en cola», «Acordes 40 %»…). Filtros rápidos: Todas, Separadas, Solo original, Con acordes y Sin acordes (con contador) | Pedido. Las etiquetas también sirven para buscar («separada», «acordes»…) |
| S15 | El motor de acordes avisa de su progreso entre la carga de torch, de librosa y del modelo, y el margen para dar por colgado un análisis sube de 120 a **300 s** (`CHORDS_STALL_TIMEOUT`) | **Fallo encontrado al probar:** la primera vez tras encender el PC, cargar torch (unos 3 GB) tardó más de 120 s y el vigilante interno marcó «U2 New Yea» como colgada. Se volvió a analizar y salió bien |

## Carpetas y edición rápida (28/11/2026)

| # | Decisión | Por qué |
|---|---|---|
| C1 | Tabla `folders` (usuario, `parent_id`, nombre, color de una paleta de 8, nota y `position`) y `songs.folder_id` (null = «Sin carpeta»). Como máximo **3 niveles**. La profundidad y los ciclos se validan en el servidor | Pedido. El servidor es la autoridad: nunca se acepta una carpeta ajena (ni para crear, mover o subir), ni una carpeta dentro de sí misma o de una subcarpeta suya, ni un cuarto nivel |
| C2 | **Borrar una carpeta no borra canciones**: sus canciones y subcarpetas pasan a la carpeta superior (o a la raíz / «Sin carpeta»). La carpeta queda en la papelera (`softDeletes`) y «Deshacer» la recupera con su contenido | Pedido. Con la papelera se puede deshacer sin guardar copias aparte |
| C3 | Borrar canciones también va a la **papelera durante 60 s** (`songs.deleted_at`): desaparecen de la lista al instante y «Deshacer» las recupera. `Song::purgeTrashed()` borra después filas y archivos; se ejecuta al abrir Canciones y desde el vigilante de los workers | Pedido: deshacer también los borrados. Los archivos no se tocan hasta que pasa el tiempo. Si una canción estaba en cola, al recuperarla se vuelve a encolar (su job se descartó al borrarla) |
| C4 | Arrastrar y soltar con **@dnd-kit/core 6.3** (npm, MIT, muy usado), con sensores de ratón (a partir de 6 px), táctil (pulsación de 250 ms) y teclado | Pedido explícito. Funciona con ratón, teclado y táctil sin tocar el HTML de las filas |
| C5 | **Detección de destino propia**: la carpeta bajo el puntero se calcula con su posición real en cada movimiento (`getBoundingClientRect`); sin puntero (teclado), se usa la estándar | **Fallo encontrado al probar:** con la barra de carpetas *sticky*, si la página se desplazaba durante el arrastre, dnd-kit corregía mal el desplazamiento y soltaba la canción **dos carpetas más abajo**. Ni remedir los destinos en cada movimiento lo arreglaba |
| C6 | Al arrastrar una canción seleccionada se mueven **todas las seleccionadas**; la carpeta de destino se resalta con un anillo del color principal; las carpetas se reordenan soltándolas en los huecos entre hermanas o se meten dentro soltándolas encima | Comportamiento habitual en exploradores de archivos |
| C7 | Selección: clic, Ctrl+clic, Mayús+clic, casilla en cada fila (táctil) y flechas. Con algo seleccionado aparece una barra fija: Mover a…, Separar, Detectar acordes, Borrar. Acciones en lote en una sola petición (`POST /songs/bulk`), que salta e informa de lo que no aplica | Pedido. Una sola petición evita estados a medias |
| C8 | **Edición en línea** reutilizable (`InlineEdit`): doble clic o F2; Enter guarda, Esc cancela y hacer clic fuera guarda. Sirve para canciones, carpetas, notas de carpeta y pistas del mezclador | Pedido. Un solo componente garantiza el mismo comportamiento en todas partes |
| C9 | **Pistas renombrables**: `tracks.label` (null = el nombre de su tipo). El tipo (`stem`) no cambia, y un nombre vacío vuelve al del tipo | Pedido: «conservando internamente su tipo original». La separación y los acordes siguen dependiendo del tipo |
| C10 | **Guardado optimista** en renombrar, mover, borrar y carpetas: el cambio se ve al instante y, si el servidor falla, se revierte con un aviso | Pedido |
| C11 | **Deshacer**: cada acción guarda cómo revertirse (pila de las últimas 20). El aviso de abajo tiene el botón «Deshacer» (8 s) y Ctrl+Z deshace lo último. Poner nombre a una carpeta recién creada no genera aviso | Pedido. Sin aviso al nombrar una carpeta nueva, porque eso no es «renombrar» y solo sería ruido |
| C12 | Menús contextuales con **Radix ContextMenu** (misma familia que el resto de la interfaz), con `modal={false}` y sin devolver el foco al cerrarse | **Dos fallos encontrados al probar:** 1) si una acción del menú abría una ventana (Borrar), al cerrarla la página quedaba con `pointer-events: none` y no respondía al ratón; 2) al cerrarse, el menú devolvía el foco a la fila y se lo quitaba al buscador de «Mover a…» o al campo de renombrar |
| C13 | «**Mover a…**» con buscador de carpetas (flechas y Enter): la alternativa sin arrastrar para teclado y móvil | Pedido |
| C14 | La **búsqueda** mira en todas las carpetas e indica la carpeta de cada resultado. Los filtros rápidos se aplican dentro de la carpeta abierta. La carpeta abierta va en la URL (`?carpeta=12` o `?carpeta=sin`) | Pedido. Con la URL, recargar la página no te saca de la carpeta |
| C15 | Subir estando dentro de una carpeta la guarda en esa carpeta; el modal de subida muestra el destino y permite cambiarlo o crear una nueva | Pedido |
| C16 | Atajos en la lista: F2, Supr, Ctrl+A, Enter, Ctrl+Z, Esc, flechas y «?» (ayuda). No actúan mientras se escribe en un campo ni con un menú o una ventana abierta. En el árbol: Enter, F2, Supr y ← → | Pedido. Así un atajo nunca se dispara por error mientras escribes |
| C17 | En móvil, el árbol se abre con un botón «Carpetas» encima de la lista | La barra lateral no cabe en pantallas pequeñas |

## Canciones desde YouTube (28/11/2026)

| # | Decisión | Por qué |
|---|---|---|
| Y1 | Motor en `tools/youtube/` con **su propio `.venv`** (Python 3.12): `yt-dlp[default]` (PyPI) y **Deno** (paquete `deno` de PyPI, publicado por «the Deno authors», deno.com, MIT), instalados juntos con `instalar.bat` | **Requisito actual de yt-dlp verificado:** para YouTube necesita un runtime de JavaScript externo; Deno 2.3 o superior es el recomendado y el único activado por defecto. También necesita `yt-dlp-ejs`, que trae el extra `[default]` y va atado a cada versión de yt-dlp. Tener Deno dentro del `.venv` evita depender del PATH y se actualiza con un `pip` igual que yt-dlp. Fuentes: [yt-dlp #15012](https://github.com/yt-dlp/yt-dlp/issues/15012), [yt-dlp/ejs](https://github.com/yt-dlp/ejs) |
| Y2 | Mejor audio disponible (`bestaudio`) convertido a **FLAC** con FFmpeg (`FFmpegExtractAudio`, `flac`). Nunca MP3 | Pedido: no perder calidad. FLAC no añade pérdidas sobre lo que da YouTube (normalmente Opus) |
| Y3 | **Seguridad:** el texto que pega el usuario nunca llega a la línea de comandos. PHP (`YoutubeEngine::parseUrl`) acepta solo hosts de YouTube y extrae los IDs con expresiones estrictas (11 caracteres para el video; 10–64 para la lista). Al script se le pasan esos IDs como argumentos separados y sin shell, y el script vuelve a validarlos. Se rechazan las listas «mix» automáticas (RD…) | Pedido explícito. Ni siquiera la URL se reenvía: el script reconstruye `https://www.youtube.com/watch?v=ID` a partir del ID |
| Y4 | **Leer antes de descargar** (`POST /youtube/inspect`): un video, con título, canal, duración y miniatura; una lista con `extract_flat` (sin descargar nada), con los datos de cada video. Si el enlace trae video y lista a la vez, se pregunta cuál quieres | Pedido. Leer una lista de 28 videos tardó unos 4 s |
| Y5 | **Importar** crea una canción por video, con estado de descarga `pending` y el título del video (editable en línea como el resto), y la pone en la cola **`descargas`**. Al terminar la descarga, la canción sigue el flujo elegido en el mismo modal de subida: separar y/o detectar acordes (que esperan a la separación) | Pedido. Reutiliza el modal y la lógica de acordes de la subida flexible |
| Y6 | La descarga es un **tercer proceso independiente** (`download_status`, `download_progress`, `download_error`…), con progreso en vivo, Cancelar (detiene el proceso real y borra lo descargado a medias), Reintentar y vigilancia de trabajos colgados (latido y 180 s sin salida), igual que la separación y los acordes | Pedido: «como las otras colas». Se reutiliza el vigilante (R1–R7) |
| Y7 | Una descarga a la vez (`WithoutOverlapping`) en su propia ventana de `iniciar.bat` («3 DESCARGAS») | YouTube limita a quien descarga mucho en paralelo, y así no compite con la separación |
| Y8 | **Duplicados por enlace:** al leer un enlace se marcan los videos que ya tienes. En una lista vienen desmarcados con «ya la tienes»; con un video sale «Omitir / Agregar de todos modos». El servidor también los omite salvo permiso explícito | Pedido: avisar y permitir omitir |
| Y9 | Lista → el modal propone **crear una carpeta con el nombre de la lista** (se puede cambiar o elegir otra) | Pedido |
| Y10 | **Errores claros en español**, clasificados en el script a partir del mensaje de yt-dlp: privado, no disponible en tu país, restricción de edad, solo para miembros, enlace no válido, no disponible, sin conexión, y «yt-dlp parece desactualizado» (con la sugerencia de actualizarlo) | Pedido |
| Y11 | Miniaturas y enlace: se guarda la URL de la miniatura solo si es `https` de los dominios de imágenes de YouTube (`ytimg.com`, `ggpht.com`, `googleusercontent.com`), y el enlace se guarda reconstruido desde el ID. En la lista, cada canción descargada lleva el ícono de YouTube con su enlace (se abre en otra pestaña, `noopener`) | No se guarda ni se pinta ninguna URL arbitraria que venga de fuera |
| Y12 | Mientras se descarga, la canción no tiene audio: no se puede abrir en el mezclador, separar, analizar ni borrar (hay que cancelar primero) | Evita estados imposibles |
| Y13 | `php artisan youtube:actualizar` (pip `--upgrade` de requirements.txt) y botón **«Actualizar yt-dlp»** en Configuración → Preferencias, que muestra la versión de yt-dlp y Deno | Pedido: YouTube cambia a menudo y yt-dlp publica arreglos casi cada semana |
| Y14 | Los tests usan un **motor falso en PHP** (`tests/Fixtures/fake_youtube.php`) con los mismos eventos JSON | Se prueba todo el flujo (validación, lectura, importación, cola, errores, cancelar y vigilante) sin internet |

## Exportar mezcla (28/11/2026)

| # | Decisión | Por qué |
|---|---|---|
| E1 | **Modelo híbrido:** la mezcla se **renderiza en el navegador** con `OfflineAudioContext` y el **servidor solo codifica** (FFmpeg) | Pedido: «lo que se exporte debe sonar igual». El navegador ya tiene las pistas decodificadas y el grafo exacto del reproductor (ganancia por pista → ganancia general). Rehacer la mezcla en FFmpeg obligaría a traducir mute/solo, volúmenes y rampas a filtros (`volume`, `afade`, `amix`), con otra curva de fundido y otra suma. Bastaría un pequeño desfase para que no sonara idéntico. El navegador, en cambio, no tiene codificador MP3 ni FLAC fiable, y FFmpeg sí (ya se usa para las ondas y YouTube) |
| E2 | Los silencios usan **la misma constante de fundido** (`SILENCE_TAU = 0,006 s`, exportada de `engine.ts`) y las mismas llamadas `setTargetAtTime` que el reproductor | Pedido: «con los mismos fundidos cortos». Un solo valor compartido: si cambia, cambian los dos a la vez |
| E3 | **Qué entra:** las pistas visibles (la «Original» solo si está a la vista) que mute/solo dejan sonar (`isAudible`, la misma función del reproductor) y con volumen > 0. Los silencios se unen y se recortan al tramo. La lógica vive en `buildMixPlan` (`lib/mixer/export.ts`), que es pura y está probada con vitest | Así se pueden probar las reglas sin navegador ni audio |
| E4 | **Sin cola:** el servidor codifica en la misma petición. No hay Reintentar en el servidor; si algo falla, el error sale en el panel y basta con volver a pulsar Exportar | Codificar 4 minutos a MP3 320 tarda 1–2 s, y toda la exportación de «Sin batería» tardó 4,3 s. Una cola añadiría espera y una ventana más sin ganar nada. El progreso (mezclando → enviando → codificando) y **Cancelar** viven en el navegador: cancelar detiene el render o aborta la subida, y no queda nada a medias en el servidor |
| E5 | **Anti-saturación por normalización:** tras renderizar se mide el pico. Si pasa de 0,98, **toda** la mezcla se multiplica por 0,97/pico. La reducción se guarda (`gain_applied`) y se muestra en dB en la lista de archivos | Pedido: evitar la saturación sin cambiar el balance entre pistas. Un limitador o compresor cambiaría la dinámica; una sola ganancia común no. Si no hace falta, no se toca nada |
| E6 | El navegador envía un **WAV PCM de 16 bits** (`encodeWav`). El servidor comprueba la cabecera RIFF/WAVE antes de pasarlo a FFmpeg y codifica: `libmp3lame -b:a 320k`, `flac` o `pcm_s16le`, con el nombre como `title` | 16 bits es lo que acaba en el archivo de todos modos. No se ejecuta FFmpeg sobre algo que no es un WAV (devuelve 422) |
| E7 | **Límite:** la subida usa `AUDIO_MAX_UPLOAD_MB` (250 MB), unos 21 minutos de WAV estéreo a 48 kHz. Si se pasa, el mensaje pide exportar un tramo más corto | Reutiliza el límite que PHP/Herd ya admite para las subidas |
| E8 | Archivos en `audio/{usuario}/{canción}/exports/{id}.{ext}` (ignorado por git), con su fila en `mix_exports`. Se descargan como «Nombre.ext» y se borran desde el mezclador. Al borrar la canción se van con su carpeta | El nombre del disco lo pone el servidor (`{id}`); el nombre legible solo se usa al descargar |
| E9 | **Mezclas guardadas** en `mixes.settings` (JSON): volumen general, `{id, volume, muted, solo}` por pista, silencios, si la Original está visible y el tramo. El servidor valida que las pistas sean de la canción y que los tiempos estén dentro de su duración | Una foto completa de lo que se oye. Cargar una mezcla la aplica al mezclador, y luego se guarda sola como cualquier otro cambio |
| E10 | **Mezclas rápidas** («Sin batería», «Sin guitarra», «Sin voz», «Sin bajo»): solo si la canción está separada y tiene esa pista. Silencian la pista, quitan los solo y exportan la canción completa | Pedido: un clic. Dejan el mezclador como suena lo exportado |
| E11 | **Nombre propuesto** «Título - sin batería» (o «solo voz y guitarra», «mezcla completa»…), más « (1.00-2.30)» si es un tramo. Usa `.` en lugar de `:` porque Windows no admite `:` en nombres de archivo. Se puede editar, y deja de actualizarse solo en cuanto se edita | Pedido |
| E12 | **vitest 3.2.4** (npm, solo desarrollo) para los tests de JavaScript (`npm run test:js`) | Las reglas de la mezcla están en TypeScript. Vitest usa la misma configuración de Vite y no necesita Babel ni Jest |

## Instalación en otra PC (28/11/2026)

| # | Decisión | Por qué |
|---|---|---|
| I1 | **Motor de separación dentro del repositorio** (`tools/separador/`), igual que `tools/acordes` y `tools/youtube`: solo `requirements.txt` (`audio-separator[gpu]==0.48.0`, `audioread==3.1.0`, las mismas versiones del separador que ya funcionaba) y `requirements-cpu.txt` (`audio-separator[cpu]`). El `.venv` y los modelos están en `.gitignore` | Pedido: que otra PC lo pueda instalar. torch y torchaudio no van en el archivo, porque la variante (CUDA 12.8 o procesador) depende de la PC y hay que instalarla antes desde el índice de PyTorch. Si no, pip instalaría el torch genérico de PyPI |
| I2 | `SEPARATOR_BIN` y `SEPARATOR_MODELS_DIR` **vacías = las del proyecto** (`tools/separador/.venv/Scripts/audio-separator.exe` y `tools/separador/modelos`). Admiten rutas absolutas o relativas, igual que el motor de acordes (`ChordEngine::resolve`) | Una PC nueva funciona sin tocar el `.env`, y la tuya sigue usando tu carpeta `separador` de siempre porque tu `.env` tiene sus rutas. Tu carpeta original no se modificó |
| I3 | **Descarga automática de modelos solo dentro del proyecto:** `Separator::canDownload()` permite usar un modelo que falta solo si la carpeta de modelos está dentro del proyecto, o si `SEPARATOR_AUTO_DOWNLOAD=true`. audio-separator lo descarga solo la primera vez que se usa. Además, el instalador baja el modelo por defecto con `--download_model_only` | Pedido: «los modelos se descargan solos la primera vez». Mantiene la regla anterior de no escribir nunca en una carpeta externa. Descargar al instalar evita que la primera separación espere la descarga y que el detector de cuelgues (180 s sin salida) la corte con una conexión lenta |
| I4 | **Instalador en PowerShell** (`instalar.ps1`) con `instalar.bat` para abrirlo con doble clic (`-ExecutionPolicy Bypass` solo para ese proceso). El `.ps1` va en UTF-8 **con BOM** y CRLF (`.gitattributes`) | PowerShell permite comprobar versiones, leer el `.env` y explicar los errores mucho mejor que un `.bat`. Windows PowerShell 5.1, el que viene con Windows, lee sin BOM como ANSI y rompería las tildes. El `.bat` evita que el usuario tenga que cambiar la política de ejecución del sistema |
| I5 | El instalador **se detiene en el primer fallo** con «Falló: … / Cómo resolverlo: …» y es **re-ejecutable**: salta lo hecho (`.env`, APP_KEY, `.venv`, modelos) y pip no reinstala lo que ya está | Pedido: «sin seguir a ciegas». Tras arreglar el problema basta con volver a ejecutarlo |
| I6 | Requisitos que comprueba: PHP ≥ 8.3 con sus extensiones, Composer, Node ≥ 22, **Python 3.12 exacto** (con `py -3.12` o `python`), FFmpeg **y ffprobe**, Git y **MySQL ≥ 8**. MySQL se prueba conectando con los datos del `.env` (usuario y contraseña incorrectos dan un mensaje distinto que «no responde»). La contraseña viaja por variable de entorno, no como argumento | Tener `mysql.exe` en el PATH no prueba que se pueda conectar; conectar sí. Windows PowerShell 5.1 pierde los argumentos vacíos al llamar a programas externos (una contraseña vacía) |
| I7 | **GPU:** si `nvidia-smi` responde, torch y torchaudio se instalan desde `download.pytorch.org/whl/cu128`; si no, desde `whl/cpu`. Con un driver anterior al 570 se avisa (CUDA 12.8 no funcionaría y se usaría el procesador). `-Cpu` fuerza la variante para procesador. Lo mismo para el motor de acordes (solo torch) | Pedido. Es la misma versión de torch (2.11.0) en las dos variantes, así que `requirements.txt` se cumple igual |
| I8 | Si el `.env` ya apunta a un separador o a un Python de acordes externos que existen, **no se instala** el del proyecto | En tu PC, ejecutar `instalar.bat` no baja 4,5 GB que no se usarían |
| I9 | La base de datos **la crea `php artisan migrate --force`** si no existe (Laravel 12 lo hace con MySQL) | No hace falta `mysql.exe` ni pedir al usuario que la cree a mano |
| I10 | **Usuario demo** `demo@acr.test` / `demo12345` con `DemoUserSeeder`, llamado desde `DatabaseSeeder`. Solo con `APP_ENV=local` (en otro entorno avisa y no hace nada). Si ya existe, no se toca, para no volver a poner una contraseña conocida | Pedido. La contraseña demo es más corta que la regla de `usuario:crear` (12): es solo para probar, y el README pide cambiarla o crear un usuario propio |
| I11 | Tu usuario real no aparece en el repositorio: se quitó el correo de `PROGRESO.md` y de un test. **Sigue en el historial antiguo** (commit de la Fase 1) porque no se reescribe la historia. La contraseña nunca se subió | Pedido. No se usa `push --force` |
| I12 | `README.md` en la raíz, para la instalación y el arranque. La guía de uso pasó de `docs/README.md` a **`docs/USO.md`** | GitHub muestra el README de la raíz. Así la instalación (para quien instala) y el uso (para quien usa) no se mezclan |
| I13 | `phpunit.xml` apunta el separador a rutas que no existen (`tests/no-existe/…`) con `SEPARATOR_AUTO_DOWNLOAD=false` | Con las rutas por defecto, en una PC donde `tools/separador` ya está instalado los tests usarían el separador real |
| I14 | **torch, torchaudio y torchvision fijados** con `tools/separador/constraints.txt`, que los `requirements` incluyen con `-c`. torchvision 0.26.0 se instala junto a torch desde el índice de PyTorch. El instalador **se detiene** si hay GPU NVIDIA y torch no es `2.11.0+cu128` con CUDA | Hallado en la prueba de instalación limpia: `onnx2torch` (dependencia de audio-separator) pide torchvision, pip traía el último de PyPI y este cambiaba torch 2.11.0+cu128 por torch 2.15.0 **sin CUDA**. La separación habría ido por el procesador sin ningún aviso. Con la restricción, pip ya no puede cambiarlos, tampoco en la instalación manual del README |

## Guitarra solista y rítmica (07/12/2026)

| # | Decisión | Por qué |
|---|---|---|
| G1 | **Dos pasos.** Paso 1: las guitarras, con el *Mel-Band Roformer Guitar* de becruily sobre la mezcla original (por defecto) o, como opción rápida, con la pista `guitar` que ya generó htdemucs_6s, sin volver a separar. Paso 2: solo esa pista pasa por el *Mel-Band Roformer Lead/Rhythm Guitar* de listra92 (`model_mel_band_roformer_ep_72_sdr_3.2232.ckpt`). Ese modelo saca la **solista** (su `target_instrument` es Lead) y la **rítmica** es guitarras − solista | Pedido. listra92 está entrenado con pistas de guitarra, no con mezclas completas. La resta hace que solista + rítmica sumen exactamente la guitarra de la que salen (medido: error 3·10⁻⁸) |
| G2 | **Implementación:** se usa la clase `MelBandRoformer` de **audio-separator 0.48.0** (fijado en `requirements.txt`), no su registro de modelos. Ese registro solo admite modelos de su lista y no incluye estos dos. Se construye con los parámetros del `.yaml`, **respetando `mlp_expansion_factor`**, y los pesos se cargan en **modo estricto** | En 0.48.0, `MelBandRoformer` acepta `mlp_expansion_factor` pero no se lo pasa al `MaskEstimator`, que usa siempre 4 (becruily usa 1 y listra92 usa 2). Tal cual, 300 de los 636 pesos no encajaban. Respetándolo, como hace MSST (donde se entrenaron), encajan los 636. El modo estricto hace que cualquier diferencia futura falle con un mensaje claro en vez de separar mal. Se avisó y se aprobó antes de hacerlo. No se modifica el paquete instalado |
| G3 | **Inferencia propia por trozos**, igual que `demix` de Music-Source-Separation-Training: `chunk_size` del `.yaml`, ventanas con fundido, relleno por reflexión, **4 solapes** por defecto, **lotes de 4** trozos, **fp16** (`torch.autocast`) en CUDA | El trozo de audio-separator se calcula con `inference.dim_t`, que en listra92 da 112 455 muestras en lugar de las 132 300 con que se entrenó. Así se controla el trozo, la guitarra pasa de un paso al otro en memoria y se escribe en float32. Medido en la RTX 5060 Ti: con 2 solapes tarda la mitad y la diferencia queda 31 dB por debajo de la señal. Los lotes aceleran poco: el paso de listra92 tarda 48 s con lote 1, 42 s con lote 4 y 41 s con lote 8 (8 usa 2,2 GB). VRAM máxima con lote 4: unos 1,3 GB |
| G4 | **Alternativa por paneo** (mid/side, sin modelo): solista = (L+R)/2 en los dos canales; rítmica = (L−R)/2 en L y su inversa en R. Suman exactamente la guitarra | Pedido como opción para rítmicas abiertas a los lados y el solo al centro. No se integró el modelo PHANTOM-CENTER: el paneo cubre ese caso sin otro modelo de varios cientos de MB |
| G5 | **Salida:** `guitar_lead` y `guitar_rhythm`. Desde la línea de comandos, **WAV float32** (`--pcm24` para 24 bits). En la web, **FLAC de 24 bits**, como el resto de las pistas. En un formato entero, si el pico pasa de 0 dBFS se **baja** esa pista, nunca se recorta | Sin pérdida de calidad y sin recorte a lo bruto |
| G6 | **Modelos** en `GUITARS_MODELS_DIR` (por defecto `tools/separador/modelos`, fuera de git). Se descargan de Hugging Face la primera vez, con la misma regla que el separador: solo si la carpeta está dentro del proyecto o `GUITARS_AUTO_DOWNLOAD=true`. Se comprueba el **SHA-256** publicado | Pedido: ruta configurable en el `.env`. Tu carpeta `separador` original no se toca. El script se ejecuta con el `python.exe` junto a `SEPARATOR_BIN` (o `GUITARS_PYTHON`) y solo lee ese entorno |
| G7 | **En la web, un trabajo aparte (`SplitGuitars`)** en la cola `separation`, con el mismo candado de GPU que la separación. **Reemplaza solo la pista `guitar`**: las demás pistas y sus ajustes del mezclador (volumen, mute, silencios) no cambian. Si falla, la canción queda como estaba, con el motivo y *Reintentar*. Lo lanzan la preferencia (al terminar cada separación) y el botón **Dividir guitarra** del mezclador | Tu biblioteca ya está separada. Volver a separar borraría los ajustes del mezclador, porque `track_settings` y los silencios se borran en cascada con las pistas. Un solo camino para canciones nuevas y viejas. Mientras se divide, la canción ya se puede usar con la guitarra entera |
| G8 | Nombres en el mezclador: **«Rítmica»** y **«Solista»**. *Sin guitarra* silencia las dos y hay una mezcla rápida nueva, *Sin guitarra solista*. Los acordes también usan `guitar_rhythm` y `guitar_lead` | «Guitarra rítmica» no cabía en la cabecera de la pista. *Sin guitarra solista* es la mezcla típica para practicar el solo || G9 | **La corrección de `mlp_expansion_factor` vive solo en `guitarras.py`** (`construir_modelo`): cambia `MaskEstimator` durante la construcción del modelo y lo devuelve a su sitio. Funciona aunque una versión futura de audio-separator ya pase el factor (no se duplica: manda el del `.yaml`). Si el módulo cambia de sitio o de parámetros, sale un error en español en vez de un traceback. **Test:** `tools/separador/tests/test_guitarras.py` comprueba que los dos modelos cargan los 636 pesos con su forma, que sin la corrección la carga falla y que una versión «que ya pasa el factor» sigue funcionando | Al actualizar audio-separator hay tres riesgos: que deje de cuadrar (el modo estricto lo detecta), que el parche choque con la versión nueva, o que el módulo se mueva. El test lo dice antes de separar mal. `requirements.txt` fija 0.48.0, así que no se actualiza por accidente |

## Volumen: ganancia, sonoridad y limitador (07/12/2026)

| # | Decisión | Por qué |
|---|---|---|
| V1 | **Medición propia con numpy y scipy** (`tools/separador/volumen.py`) en lugar de pyloudnorm | pyloudnorm habría que instalarlo en el Python de la carpeta `separador` original, que no se toca. numpy y scipy ya están. Aprobado |
| V2 | **Sonoridad según ITU-R BS.1770 / EBU Tech 3341:** filtro K como dos biquads con los coeficientes calculados para cualquier frecuencia de muestreo (a 48 kHz son idénticos a la tabla de BS.1770, comprobado a 10⁻¹⁰), bloques de 400 ms con 75 % de solape, compuerta absoluta −70 LUFS y relativa −10 LU, pesos 1,0 / 1,41. M y S máximos con la ventana deslizando muestra a muestra (medidor de archivos) | Validado con las señales de la tabla 1 de Tech 3341 (casos 1–6, 9, 10, 12, 13) a 48 y 44,1 kHz: todas a ±0,04 LU como mucho. Con pyloudnorm en un entorno aparte: idéntico (±0,000) con su filtro exacto (`DeMan`) y +0,04 LU respecto a su filtro por defecto, que es una aproximación del filtro K |
| V3 | **Pico real con sobremuestreo x4** (FIR Kaiser de 48 coeficientes por fase), nunca el pico de muestra. Casos 15–23 de Tech 3341 dentro de tolerancia (±0,02 dB en 15–19). **Además, el limitador comprueba su techo con x16 cerca de los picos** | Con música real, x4 se quedó corto: una pista limitada a −1,000 dBTP medía −0,928 con x16. Con x8, −0,967. Medir x16 en toda la pista duplica el tiempo; hacerlo solo a menos de 1 dB del máximo da el mismo valor (hay un test) y apenas cuesta |
| V4 | **Limitador con anticipación de 5 ms y liberación de 100 ms, estéreo enlazado.** La ganancia necesaria se calcula muestra a muestra desde la envolvente de pico real; un mínimo hacia adelante la baja **antes** del pico; la liberación es exponencial (con un máximo acumulado en escala logarítmica, sin bucles en Python) y una media de 5 ms suaviza las rampas. Matemáticamente la ganancia nunca queda por encima de la necesaria, así que no hay recorte | Pedido: sin recortar a lo bruto. Un seno de 1 kHz subido 12 dB sale con los armónicos por debajo de −80 dB: no se deforma. Los dos canales reciben la misma ganancia, así que la imagen estéreo no se mueve |
| V5 | **Opciones:** `--gain-lead`, `--gain-rhythm`, `--gain PISTA=DB` y `--lufs`. Con `--lufs` la ganancia se **suma** al objetivo (−14 LUFS y la solista +3 dB = −11). El limitador quita algo de sonoridad: se corrige la ganancia hasta quedar a ±0,05 LU. Máximo +30 dB | Combinar las dos cosas es útil («todo a −14 y la solista un poco más»). Más de +30 dB solo pasa en pistas casi en silencio |
| V6 | **Salida WAV float32 o 24 bits (`--pcm24`)**; con `.flac`, 24 bits. `volumen.py` nunca sobrescribe las pistas de entrada (la carpeta de salida no puede ser la misma) | Pedido. Sin pérdidas |
| V7 | **En el mezclador web, cada pista sube hasta +12 dB** (volumen hasta 3,981 = `TrackSetting::MAX_VOLUME` y `MAX_VOLUME` en `limiter.ts`). El deslizador conserva la escala de siempre de 0 a 100 % en su primera mitad, y la segunda mitad va de 0 a +12 dB. Doble clic = 100 % | Plan aprobado. La parte que ya se usaba no cambia de escala |
| V8 | **Reproductor:** el compresor del navegador (`DynamicsCompressorNode`) como limitador: umbral −2 dB, ratio 20, ataque 0. Se compensa su ganancia automática (especificación de Web Audio: (1/curva(1))^0,6). **Solo actúa si alguna pista pasa de 0 dB**; si no, queda en ratio 1. **Exportación:** con refuerzo, la mezcla renderizada pasa por el mismo limitador de pico real que `volumen.py`, portado a TypeScript (`limitTruePeak`) | Un limitador propio en tiempo real (AudioWorklet) necesita https, y la app se sirve por `http://….test`. Medido en Chrome 158: con ratio 1 la salida es idéntica (solo 6 ms de retardo); +12 dB salen a −1,01 dBFS y +18 dB a −0,77, sin saturar. El −1 dBTP exacto lo garantiza la exportación. Sin refuerzo, la exportación es la misma de antes (anti-saturación E5) |

## Falta de memoria en la GPU (07/12/2026)

| # | Decisión | Por qué |
|---|---|---|
| M1 | Si la separación (`SeparateSong`) o la división de la guitarra (`SplitGuitars`) terminan con un error de memoria, **se reintenta una vez**: se borra la carpeta de trabajo, se espera `GPU_RETRY_WAIT` s (5) a que el controlador recupere la memoria del proceso terminado y se relanza. Si vuelve a fallar: **«Memoria insuficiente: cierra otros programas… y pulsa Reintentar. Se intentó dos veces.»** El detalle técnico queda en el log | Pedido tras el fallo «Memory allocation failure» de la prueba de la fase 13 (con 4,9 GB de RAM libre), que al repetir funcionó. La memoria la tenía el proceso de Python: al terminar se libera, por eso basta con esperar y relanzar. Un solo reintento para no tener la GPU ocupada con algo que no va a funcionar |
| M2 | Se reconoce por la salida del proceso (`App\Services\GpuMemory`): «Memory allocation failure», «CUDA out of memory», `OutOfMemoryError`, «CUDA error: out of memory», `CUBLAS_STATUS_ALLOC_FAILED`, `cudaErrorMemoryAllocation` y la falta de RAM de torch. **Solo se mira la salida del último intento.** Los demás errores no se reintentan | Un error de otro tipo (modelo dañado, archivo ilegible) fallaría igual la segunda vez |
| M3 | Si el usuario cancela mientras se espera el reintento, no se relanza | Cancelar siempre gana |

## Trabajos «colgados» y recuperación (07/12/2026)

Diagnóstico: con «The crush of love» (#46), la separación terminó en 25 s (22:48:20 → 22:48:45) y los acordes a las 22:48:53. Pero el **mezclador no consultaba el estado de la separación**: mostraba «Separando las pistas… recarga cuando termine» con los datos del momento en que se abrió. Al no recargar, parecía colgado. Al cerrar las ventanas de `iniciar.bat` (22:49:51) se cortaba el paso siguiente, la división de la guitarra, que había empezado a las 22:48:45. La canción quedaba incompleta. Python no se colgó y PHP sí se enteró: no hubo avisos del vigilante, ni carpetas bloqueadas, ni `failed_jobs` nuevos, ni procesos huérfanos.

| # | Decisión | Por qué |
|---|---|---|
| H1 | El mezclador **vigila la separación** de su canción (`useSeparationWatch`, `GET /songs/status?id=N` cada 2,5 s). Muestra la posición en la cola o el %, y al terminar **recarga sola** las pistas y el recuadro de la guitarra | Causa raíz. La lista de canciones ya lo hacía; el mezclador no |
| H2 | El **vigilante cubre también la división de la guitarra**: sin latido 90 s (`SplitGuitars::beatKey`), mata el Python (solo si su línea de comandos tiene la carpeta de la canción), borra `guitarras/`, la marca «se interrumpió… Pulsa Reintentar», quita su trabajo de la cola y libera la GPU si nada más la usa | Antes solo se *mostraba* como interrumpida: el proceso, el trabajo reservado y el candado se quedaban |
| H3 | **`php artisan audio:recuperar`** (`QueueRecovery`) antes de arrancar cada worker en `iniciar.bat`. Reanuda separaciones, divisiones de guitarra, acordes y descargas que estaban en marcha sin latido o que el vigilante marcó «se interrumpió» en las últimas 24 h. También vuelve a encolar los pasos «en cola» sin trabajo (o con un trabajo reservado hace más de 60 s por un worker muerto), la guitarra pedida que nunca se encoló y los acordes que esperaban a una separación ya terminada | Pedido: «reanuda los pasos que falten en vez de dejarlas incompletas» |
| H4 | Cada paso interrumpido se reanuda **una sola vez** en 6 h. Si se vuelve a interrumpir, o no se puede reanudar (falta el original o la guitarra entera), queda con un **error claro y Reintentar** | Evita bucles si algo hace caer al worker siempre en la misma canción |
| H5 | Los trabajos que **siguen latiendo no se tocan**, y la recuperación usa un candado | Con tres ventanas, una puede arrancar mientras otra trabaja |
| H6 | Hay dos «latidos». **PHP vivo:** `heartbeat_at` cada 2 s, se da por muerto a los 30 s (90 s la guitarra). **Python vivo:** salida nueva; colgado tras `SEPARATOR_STALL_TIMEOUT` (180 s), `GUITARS_STALL_TIMEOUT` (300 s), `CHORDS_STALL_TIMEOUT` (300 s) y `YOUTUBE_STALL_TIMEOUT` (180 s). Un colgado **no se reanuda solo** (se repetiría): error con Reintentar | Un cuelgue de Python lo detecta el propio job. Si el worker está congelado o muerto, lo detectan el vigilante de los otros workers y la web |
| H7 | **Modo de edición rápida desactivado** en las tres ventanas: `iniciar.bat` ejecuta cada worker como hijo de `tools/consola-sin-edicion-rapida.ps1` (`SetConsoleMode` sin `ENABLE_QUICK_EDIT_MODE`) | En la consola clásica, un clic congela al worker. `cmd.exe` restaura el modo de la consola al terminar cada programa (comprobado), así que cambiarlo en un paso aparte no dura; lo heredan los hijos del script. En Windows Terminal, seleccionar no congela |
| H8 | Los workers **se reinician solos si cambia el código** (`WorkerCodeVersion`: fecha y número de archivos de `app`, `config`, `routes`, `.env`…; entre trabajo y trabajo, como mucho cada 10 s). Usa el mismo mecanismo que `queue:restart` | Un worker mantiene el código con el que arrancó: tras una actualización mezclaba clases viejas y nuevas |
| H9 | Se limita también lo que el proceso escribe **justo al terminar** (máximo 400 KB en el log) | Lo encontró el test de «mucha salida»: 24 MB escritos al final llegaban enteros a `songs.log` |
| H10 | Las **tuberías no se bloquean**: en Windows, Symfony Process escribe la salida en archivos temporales, no en tuberías, y el bucle lee las dos salidas cada 0,25 s. El *timeout* del worker (`--timeout`) no actúa en Windows (no hay pcntl); los límites los controla el propio bucle | Comprobado en `WindowsPipes` y con tests de 24 MB de salida |
| H11 | Cada trabajo empieza su parte de «Ver log» con **«Dispositivo: cuda (GPU) · torch X»** (`DeviceInfo`). En la separación sale de lo que escribe audio-separator («PyTorch Version», «setting Torch device to CUDA»); en la guitarra, de la línea de `guitarras.py`; en los acordes, de un evento nuevo `{"tipo":"dispositivo"}` de `acordes.py`, que además corrige `chords_model` con el dispositivo real. La guitarra y los acordes leen el log **actual** antes de añadir su parte | Pedido: «la GPU parece trabajar poco». Confirmado: la #46 se separó desde la cola con `CUDA` y torch `2.11.0+cu128` en 25 s, la guitarra en `cuda` (RTX 5060 Ti, fp16) y los acordes en `cuda`. La guitarra y los acordes se ejecutan a la vez: con el log leído al empezar, uno borraba la parte del otro |

## Fase A: pistas en FLAC de 16 bits (07/12/2026)

| # | Decisión | Por qué |
|---|---|---|
| A1 | El procesamiento interno escribe **WAV** (audio-separator `--output_format WAV`; `guitarras.py --formato WAV --pcm24`). Al guardar, cada pista se codifica a **FLAC de 16 bits** con FFmpeg (`StemEncoder`) | Pedido. El WAV de 24 bits de `guitarras.py` ya baja el volumen si pasaría de 0 dBFS, así que nunca hay recortes |
| A2 | **Sin dither** | Decisión del usuario. Con dither, las pistas casi en silencio ocupaban hasta un 20 % más. El error de truncar queda en −96 dBFS (−84 dBFS con +12 dB de refuerzo) |
| A3 | Antes de reemplazar, se comprueba que el resultado sea FLAC, de 16 bits y con la misma duración (±0,05 s). Se escribe en un temporal; si falla, la pista se queda como estaba y el log lo avisa | Nunca perder una pista por una conversión rota |
| A4 | **Los originales no se convierten** (24 bits): son la fuente de futuras separaciones. Las canciones nuevas guardan el original como hasta ahora | Decisión del usuario |
| A5 | Las pistas de htdemucs **ya eran de 16 bits efectivos**: audio-separator (con pydub) convierte a `int16` antes de escribir, y el FLAC de 24 bits solo rellenaba con ceros (astats: «Bit depth 15/16/16/16»). Para ellas el cambio no pierde nada. Las de `guitarras.py` sí eran de 24 bits reales | Comprobado en `common_separator.py` (0.48.0) y midiendo los archivos |
| A6 | `php artisan audio:flac16 [--simular]` convierte las pistas antiguas (`.wav` → `.flac`, actualiza `file_name` y `size`), salta las canciones en proceso y las ya convertidas, y no toca los originales | Se puede repetir sin riesgo |

## Fase B: importar listas de YouTube (08/12/2026)

| # | Decisión | Por qué |
|---|---|---|
| B1 | Varios videos (o una lista) forman un **lote** (`youtube_imports`); cada canción apunta a él con `youtube_import_id`. El avance («12 de 50») **se cuenta con las canciones** que ya consulta la lista cada 2,5 s: terminadas = lista + con error + canceladas | Sin consultas nuevas ni contadores que se desajusten. Si borras una canción, el total baja solo |
| B2 | **Pausar** pasa las canciones en cola a `download_status = "paused"` y borra sus trabajos de la cola; la que se está descargando termina. **Reanudar** las devuelve a `pending` y las encola de nuevo **en su orden** | Pedido: «las pendientes salen de la cola y vuelven». Un estado propio evita que la recuperación al arrancar el worker las vuelva a encolar (solo mira `pending`) |
| B3 | **Espera entre descargas**: `YOUTUBE_DELAY` (8 s por defecto). El trabajo guarda cuándo terminó la última descarga en la caché y, antes de la siguiente, espera lo que falte, mirando cada segundo si la canción se pausó, canceló o borró | Va en el propio trabajo, así el orden de la cola se respeta. Afecta a todas las descargas seguidas, no solo a las de una lista. Un video suelto, sin descargas recientes, no espera |
| B4 | Las que fallan se saltan y la lista sigue (ya era así); cada una se puede reintentar. **Cancelar pendientes** cancela las que esperan o están en pausa, no la que se descarga | Pedido |
| B5 | El límite por importación sube de 200 a **1000** (`YOUTUBE_MAX_BATCH`) | Pedido. Con 8 s de espera, 1000 videos son al menos 2,2 h solo de esperas |
| B6 | Un video suelto no crea lote. Al terminar, el lote queda como resumen hasta cerrarlo con la X (`dismissed_at`); no se puede cerrar con descargas pendientes | El panel solo aparece cuando aporta algo |

## Reproducción continua entre canciones (08/12/2026)

| # | Decisión | Por qué |
|---|---|---|
| R1 | **Un solo AudioContext para la app** (`output-bus.ts`): cada canción («deck») tiene su fundido y todas van a un bus común con el volumen general y el limitador | Para que dos canciones suenen a la vez, en el mismo reloj (cortes sin hueco) y el limitador vea la suma |
| R2 | El limitador del bus actúa con alguna pista reforzada (como antes) **o con dos canciones sonando a la vez** | Pedido: la suma en el crossfade puede pasar de 0 dBFS aunque ninguna pista tenga refuerzo. Sigue siendo el compresor del navegador hasta la fase E (−1 dBTP exacto) |
| R3 | Crossfade de **igual potencia** (seno/coseno), 0–12 s, programado en el reloj del AudioContext; con 0 s la siguiente empieza en la muestra exacta del final | Sin bajón a mitad del fundido y sin huecos |
| R4 | El final/inicio real de la música: primera y última muestra por encima de **−45 dBFS** en alguna pista que suene con la mezcla actual (el inicio se recorta como mucho 15 s) | No esperar silencios finales; una intro suave no se salta entera |
| R5 | Cada canción suena con **su mezcla guardada**; «Mantener mi mezcla» copia volumen/mute/solo por tipo de pista, nunca los silencios, y no se guarda en la otra canción hasta que la cambies | Pedido: «la siguiente no debe heredar eso salvo que lo pida» |
| R6 | Se precarga la siguiente 20 s antes del crossfade (endpoint `songs/{id}/mixer/data`). Al cambiar, se abre su página y **adopta el deck ya sonando**; el que termina se suelta al acabar su fundido | Sin pausa al cambiar ni segunda descarga. Si la precarga no llegó a tiempo, se abre la siguiente y empieza sola al cargar |
| R7 | La lista es la **carpeta** de la canción (o «sin carpeta»), en el orden elegido para la lista de canciones, solo con las que ya tienen audio. Los ajustes van en `localStorage` | Como la hoja de acordes: son controles de escucha de este navegador |
| R8 | La fase D se hace en el navegador (sin renderizar mezclas en el servidor): clic derecho en la carpeta → «Reproducir todo» / «en aleatorio» activa la reproducción continua y abre la primera, que empieza sola | Se reaprovecha el motor del mezclador; cada canción con su mezcla guardada, como pedía D |
| R9 | **Crossfade de video:** el `<video>` se crea a mano (no con React) para poder sacarlo de la página que termina; queda flotando en su sitio y se desvanece durante el crossfade, y la página siguiente lo pone encima del suyo y termina el fundido | Un fundido encadenado de video igual al del audio, sin cortes mientras se carga la página siguiente. Si se pasa de canción en pantalla completa, el navegador sale de ella |


## Zonas activas y botón ▶ sobre el video (13/12/2026)

| # | Decisión | Por qué |
|---|----------|---------|
| Z1 | Las zonas activas se guardan en la misma tabla que los silencios (`scheduled_silences.kind` = `silence` o `zone`); cada pista guarda su modo (`region_mode`) y el interruptor `zones_off` en `track_settings` | Un solo guardado y un solo límite (500). Las mezclas antiguas, sin tipo, cargan como silencios |
| Z2 | El motor y la exportación no cambian: reciben los **silencios efectivos** (`effectiveSilences`) = silencios + todo lo que queda fuera de las zonas. Sin zonas o con ellas apagadas, solo los silencios | Mismas rampas (SILENCE_TAU, ~18 ms) y el silencio gana dentro de una zona sin código extra; reproductor y archivo exportado suenan igual |
| Z3 | El modo solo decide qué crea el arrastre (Shift: lo otro); las zonas que existan se aplican siempre, salvo con «Zonas apagadas» | Pedido. Apagar sin borrar sirve para comparar |
| Z4 | Silencios y zonas se mueven (centro) y se redimensionan (bordes, mínimo 0,1 s); un clic sin arrastrar salta a ese momento | Pedido: antes los silencios solo se creaban y borraban |
| Z5 | Clic sobre el video = reproducir/pausar tras 250 ms; dos clics en ese tiempo = pantalla completa sin tocar la reproducción. En el video flotante, mover más de 5 px es arrastrar y no reproduce | Pedido. El doble clic no para y arranca el audio |

## Corte del final de la canción (19/12/2026)

| # | Decisión | Por qué |
|---|----------|---------|
| E1 | Un solo corte por canción (`songs.end_cut`, `songs.end_fade`), para todas las pistas a la vez; no hay corte por pista | Pedido: «cortadas en grupo». Así las pistas nunca quedan desparejas |
| E2 | No destructivo: el audio no se toca; el motor y la exportación terminan en el corte. Un nodo de ganancia propio (`tail`) hace el fundido, separado del crossfade (`out`) | Se puede mover o quitar cuando quieras; el fundido del corte y el del crossfade se combinan sin pisarse |
| E3 | Fundido de igual potencia (coseno), 4 s por defecto, de 0 (seco) a 20 s | La misma curva que el crossfade; suena natural y sin bajón brusco |
| E4 | El final efectivo (`engine.end`) lo usan la posición, el final de la reproducción y `musicBounds`: la reproducción continua cambia de canción en el corte | La siguiente entra donde termina la música que se oye |

## Afinación y cambio de tono (20/12/2026)

| # | Decisión | Por qué |
|---|----------|---------|
| P1 | Módulo Python propio (`tools/afinacion/afinacion.py`) llamado desde Laravel como los demás motores (JSON por líneas), con el Python de `tools/acordes` (ya tiene librosa, soundfile y soxr) más pyrubberband | El proyecto es Laravel; no hace falta otro entorno de varios GB |
| P2 | No se instala Demucs aparte: se transponen las pistas que ya separó audio-separator (htdemucs / htdemucs_6s), guardadas por canción. Sin separar, se transpone el original | Las pistas ya están en caché y separar de nuevo sería repetir el trabajo |
| P3 | Corrección y semitonos en **un solo procesamiento** por pista (semitonos − cents/100) con rubberband R3 (`--fine`, `--formant` en la voz). pyrubberband escribe sus temporales en float de 32 bits (no en 16). Las pistas van en paralelo | Calidad: una sola pasada y sin perder resolución; rubberband usa un núcleo por proceso |
| P4 | El resultado no se guarda encima de las pistas: va a una caché por versión (`tono/+2st_440_<huella>`, las 3 últimas) y `pitch_version` dice cuál suena. La huella incluye pistas, afinación y archivos de origen; si cambian las pistas, se descarta | No destructivo, volver atrás es instantáneo y nunca suena una versión vieja tras volver a separar |
| P5 | Los acordes no se vuelven a analizar: se muestran transpuestos en el navegador y, al corregir uno, se guarda en el tono original | Pedido. Las correcciones a mano sirven para cualquier tono |
| P6 | Cola «acordes» (procesador, no GPU). La afinación pasa a la CQT del motor de acordes (`tuning=`, en bins de 50 cents) solo si se desvía más de ±5 cents | No frena las separaciones; dentro de ±5 cents no cambia nada del análisis actual |
| P7 | pyin con la rejilla alineada a A440 (fmin en una nota exacta, pasos de 2 cents) y con el triple de peso que `estimate_tuning` | Con fmin arbitrario, pyin tenía un sesgo de unos 2 cents. Con tonos de prueba el error queda en ≤1,2 cents |
