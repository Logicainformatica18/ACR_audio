# Progreso

## Paso A — Limpieza ✅

- Se eliminó la app de citas: modelos, controladores, páginas, componentes, rutas, migraciones, seeders, factories, tests, eventos, exportaciones, correos, configuraciones, archivos públicos y workflows de GitHub. El detalle está en `INVENTARIO_LIMPIEZA.md`.
- Paquetes quitados. Composer: Spatie, Reverb, Pusher, Excel y Sanctum. npm: Echo, Pusher, Socket.IO, jQuery, DataTables y Recharts.
- Paquetes actualizados dentro de sus versiones: Laravel 12.74. Sin avisos de seguridad en Composer ni en npm.
- `.env` y `.env.example` limpios: `APP_NAME="ACR Audio"`, `APP_URL=http://acr_audio.test` y `FILESYSTEM_DISK=local`.
- Base de datos MySQL `audio` creada y migrada.
- `php.ini` de Herd con límites de subida de 256M/260M. Herd reiniciado.
- Verificado:
  - `npm run types` y `npm run build` sin errores.
  - 26 tests pasan.
  - `http://acr_audio.test/login` responde 200.
  - `/dashboard` sin sesión redirige al login.
  - Las rutas viejas (`/supports`, `/clients`) dan 404.

## Fase 1 — Usuario, base de datos y configuración ✅

- Comando `php artisan usuario:crear` (opciones `--nombre`, `--email`, `--password` y `--generar`). Se creó el usuario administrador (sus datos no están en el repositorio).
- Registro público desactivado: rutas, controlador y página eliminados.
- Migraciones y modelos de canciones, pistas, ajustes de pista, silencios programados y preferencias de usuario, con claves foráneas en cascada.
- Disco `audio` con `AUDIO_STORAGE_PATH`. Variables `SEPARATOR_*` y `AUDIO_MAX_UPLOAD_MB` en `.env` y `.env.example`.
- `.gitignore`: carpeta de audios, extensiones de audio y `.env.*`.
- Mensajes en español (`lang/es`).
- Corregido `SESSION_DOMAIN`, que impedía el login (ver `DECISIONES.md`, L14).
- Verificado:
  - 32 tests pasan.
  - Login real en `http://acr_audio.test` con contraseña correcta e incorrecta.
  - "Recordarme" crea la cookie `remember_web` y la sesión sigue tras borrar la cookie de sesión, que es lo que pasa al cerrar el navegador.

## Fase 2 — Subida y lista de canciones ✅

- Página **Canciones** (`/songs`), con entrada en el menú lateral.
- Zona para arrastrar uno o varios archivos (o hacer clic). Se suben de uno en uno con barra de progreso, porcentaje y mensaje de error claro por archivo.
- Validación en navegador y servidor: extensión, tipo real y tamaño (máximo 250 MB).
- Lista de canciones del usuario con estado (En cola, Procesando, Lista, Error), formato, tamaño, duración y fecha.
- `SongPolicy`: cada usuario solo ve sus canciones.
- nginx de Herd ampliado a 260M (antes cortaba en 128M).
- Verificado:
  - 38 tests pasan.
  - Subida real por Herd de un MP3 de 0,7 MB y un WAV de 198 MB (ambos 201).
  - Un texto renombrado a `.mp3` se rechaza (422).
  - Los archivos quedan en `storage/app/private/audio/{usuario}/{canción}/original.ext`.
  - Las canciones de prueba se borraron después.

## Fase 3 — Separación en cola con estado en vivo ✅

- Al subir una canción se encola el job `SeparateSong`, que ejecuta audio-separator (`htdemucs_6s`, salida FLAC) con la GPU.
- `iniciar.bat` arranca el worker. Si se cierra por un error, se reinicia solo.
- Estado en vivo en la lista:
  - **En cola**: posición en la cola y aviso si `iniciar.bat` parece cerrado.
  - **Procesando**: barra con % y tiempo transcurrido.
  - **Lista**.
  - **Error**: resumen del fallo, botón "Ver log" y botón "Reintentar".
- **Prueba real** con una **copia** de `D:\Pistas\Ballad Backing Track in A Minor _ C Major.mp3` (el original no se tocó; hash comprobado):
  - Canción de 4:21 separada en **24 s**, con 6 pistas FLAC (voz, batería, bajo, guitarra, piano y otros).
  - `nvidia-smi` durante la separación: **GPU al 84–87 %**, VRAM de 1,9 → 3,4 GB y `python.exe` (el de audio-separator) en la lista de procesos de la GPU. Al terminar volvió a 1 %.
  - El log confirma: "CUDA is available in Torch, setting Torch device to CUDA".
- La carpeta `separador` no se modificó (fechas de `modelos\` sin cambios).
- 46 tests pasan.

## Fase 4 — Mezclador con guardado automático ✅

- `referencias/mezclador.html`: copia del mezclador original.
- Botón **Abrir mezclador** en las canciones listas. Página `/songs/{id}` con:
  - las pistas cargadas automáticamente (barra de carga)
  - la onda de cada pista
  - reproducir/pausar, volver al inicio y reloj
  - volumen general
  - M (mute), S (solo) y volumen por pista
  - clic en la onda para saltar y arrastrar para programar un silencio
  - formulario de silencios (Desde/Hasta con botón "Ahora"), lista con Ir/Quitar y "Quitar todos" con confirmación
  - atajos de teclado
- Audio servido por `/songs/{id}/tracks/{pista}/audio` (solo el dueño), con soporte de Range.
- Guardado automático en la base de datos de volumen, mute, solo, silencios y volumen general, con indicador de estado.
- Verificado:
  - 54 tests pasan.
  - Por HTTP real: audio completo (200, `audio/flac`) y parcial (`Range: bytes=1000-1999` → 206 con `Content-Range`). Sin sesión → login.
  - En **Microsoft Edge** (modo invisible, controlado con puppeteer-core):
    - las 6 pistas cargan y se decodifican en 2 s
    - reproduce y pausa
    - mute, volumen y silencio creado arrastrando se guardan solos con **una** petición
    - **al recargar la página siguen ahí**
    - la tecla `2` silencia la pista 2
    - modo oscuro correcto
    - sin errores en la consola

## Fase 5 — Búsqueda, renombrar, borrar y mejoras ✅

- **Buscar** canciones (instantáneo, sin importar tildes) y **ordenar** (recientes, título o estado; se recuerda).
- Menú **⋯** de cada canción: **Renombrar** (ventana con el título) y **Borrar** (pide confirmación; borra filas y archivos; bloqueado mientras se separa).
- **Preferencias** (Configuración → Preferencias): modelo de separación, orden, atajos de teclado y volumen general.
- **Descargar** cada pista desde el mezclador con un nombre legible.
- **Panel** con resumen: canciones, listas, en cola, con error, minutos y espacio en disco.
- Al borrar la cuenta se borran también sus archivos.
- **Incidente corregido:** algunos tests borraban la carpeta real `audio/1` (ver `DECISIONES.md`, F5.10). Ahora ningún test puede tocar los audios reales, comprobado con un archivo testigo. La canción de prueba se restauró volviendo a separarla.
- Verificado:
  - **63 tests** pasan.
  - Prueba completa en **Edge** con otra **copia** de `D:\Pistas`:
    1. login
    2. subida
    3. "En cola" con aviso de `iniciar.bat`
    4. worker → "Procesando" 0 → 21 → 85 → 100 % → "Lista" en 21 s sin recargar
    5. búsqueda "corazon" → 1 resultado; "zzz" → mensaje vacío
    6. renombrar
    7. mezclador y descarga `Corazón (renombrada) - Voz.flac`
    8. borrar: Cancelar la conserva; Borrar la elimina con su carpeta
    9. preferencias guardadas
    10. panel con datos correctos
    11. mezclador en modo oscuro, sin errores en consola
  - El trabajo de una canción borrada mientras estaba en cola se descartó sin error (`failed_jobs` = 0).

## Fase 6 — Reconocedor de acordes con IA ✅

- **Motor** en `tools/acordes/`:
  - su propio `.venv` (Python 3.12, torch 2.11.0+cu128), independiente del separador
  - instalación con `instalar.bat`
  - pesos descargados del repositorio oficial y verificados con SHA-256 (fuera de git)
- **Comparación** BTC vs madmom con 4 canciones separadas (2 de ellas, copias nuevas de `D:\Pistas`). Ganó **BTC con vocabulario grande**; ver `DECISIONES.md`, F6.1.
- **Laravel:**
  - tabla `chords` y campos del análisis en `songs`
  - job `AnalyzeChords` en la cola **`acordes`**, que lee la salida del motor en vivo y guarda cada acorde al llegar
  - se encola solo al terminar cada separación
  - rutas para consultar, corregir y volver a analizar
  - comandos `acordes:analizar` y `ondas:calcular`
  - `iniciar.bat` abre **dos ventanas**
- **Mezclador:**
  - fila de acordes alineada con la línea de tiempo y una vista ampliada que se desplaza
  - indicador grande con el acorde actual y el siguiente
  - tonalidad
  - clic para saltar; doble clic o clic derecho para corregir
  - hoja de acordes que se puede mostrar u ocultar
  - "Volver a analizar"
- **Ondas precalculadas** al separar, guardadas en `tracks.peaks`. Se dibujan al abrir el mezclador.
- **Canciones que ya existían:** se ejecutaron `ondas:calcular` (24 pistas en 10 s) y `acordes:analizar` (4 canciones: A menor, E menor, A menor y B menor; unos 6–7 s cada una).
- **Verificado:**
  - **79 tests** pasan (16 nuevos, con un motor falso en PHP).
  - `npm run types`, `npm run build` y `eslint .` sin errores.
  - **Prueba completa en Edge** con una canción nueva: una **copia** de *Hotel California* de `D:\Pistas`, de 6:31 (hash comprobado).
    1. Subida, "En cola" y "Procesando". Separación en 33 s, con las ondas incluidas.
    2. "Lista" sin recargar, y el análisis de acordes queda en su cola.
    3. Mezclador: las **ondas se ven a los 0,27 s** y el audio está listo a los 3,8 s.
    4. Reproduciendo, se arranca la ventana de acordes: "En cola" → "Analizando… 1 %" → "8 %" → acordes en pantalla con "Analizando… 99 %" y la tonalidad provisional "B menor" → listo. El análisis tardó **8 s**.
    5. El resultado es la progresión real de la canción: **Bm F#7 A E7 G D Em F#7**.
    6. El indicador y el resaltado siguen a la reproducción (G → D → Em7). Clic en un acorde = salto.
    7. Corrección con doble clic ("D" → "Dmaj7, corregido a mano") y con clic derecho. "H7" da un error claro.
    8. **Cerrar y volver a abrir:** 148 acordes visibles a los **0,31 s** y **0 consultas** a `/chords` en 5 s: salen de la BD.
    9. **Volver a analizar** (con confirmación): la corrección **se conserva**, también tras recargar la página.
    10. Modo oscuro y ancho de móvil (420 px) correctos. Sin errores en la consola.
  - Las correcciones de prueba se quitaron después y la canción se volvió a analizar. Queda en tu lista como ejemplo; puedes borrarla.
  - `iniciar.bat` probado en seco (una copia en la que el worker escribe en un archivo): abre las dos ventanas con su cola cada una.
  - `D:\Pistas` y la carpeta del separador **sin cambios**: 0 archivos modificados hoy.

## Incidente 27/11/2026: canción atascada en "Procesando 39 %" ✅ resuelto

**Qué pasó.** "Joe Satriani The Crush of Lov" (canción 12) se quedó en "Procesando" al 39 % durante minutos, no se podía borrar y bloqueaba a otra copia que estaba en cola (canción 13).

**Diagnóstico:**
- **Laravel y Windows:** el log de Laravel no tiene ningún error entre las 01:55 y las 02:02, y el registro de eventos de Windows tampoco (no hubo cierre inesperado de PHP ni de Python).
- **El proceso de separación desapareció:**
  - empezó a las 01:58:01 y su último avance (39 %) se guardó a las **01:58:09**;
  - a las 02:01 no quedaba **ningún** proceso de audio-separator ni el worker que lo lanzó;
  - la carpeta `work` estaba vacía, así que no siguió trabajando por su cuenta;
  - las dos ventanas actuales de `iniciar.bat` se abrieron a las 01:59:27.
- **Conclusión:** la ventana del worker de separación se cerró (o se interrumpió) con la canción a medias, y se llevó consigo a audio-separator. Que no haya rastro en ningún log solo encaja con eso.
- **GPU y acordes:** con `nvidia-smi` la GPU estaba en reposo (7 %) y sin ningún proceso Python. El worker de acordes **no** competía por la GPU: no tenía trabajo (todas las canciones se habían analizado antes de las 01:45).
- **La GPU sí se usa desde la cola:** con el worker real de `iniciar.bat`, la canción 13 se separó en unos 20 s con la GPU al 87–88 % y `python.exe` en la lista de procesos de `nvidia-smi`.

**Por qué no se recuperó sola** (tres fallos de la app):
1. La canción quedó en `processing` para siempre: nada detectaba que el worker había muerto.
2. El job siguió **reservado** en la tabla `jobs`. Con `retry_after` de 65 min, no se habría reintentado hasta entonces.
3. El bloqueo de la GPU (`WithoutOverlapping`) quedó tomado **65 min**, así que la copia en cola se reintentaba cada 15 s sin poder empezar. Además, borrar estaba prohibido mientras "procesaba".

Y un cuarto fallo, encontrado al probar: **el bucle de `iniciar.bat` nunca reiniciaba al worker.**
- `php` en Herd es `php.bat`, y un `.bat` que llama a otro sin `call` no vuelve.
- Por eso, en cuanto un worker terminaba (por un error, por memoria o por `queue:restart`), **se cerraba la ventana entera**.

**Caso actual:** no había proceso que terminar.
- La canción 12 se marcó como Error con un mensaje claro.
- Se quitaron su job y el bloqueo, y se borraron sus archivos a medias.
- La cola siguió sola con la canción 13, que se separó bien.

**Solución, para que no vuelva a pasar:**
- **Latido y vigilante** (`QueueWatchdog`):
  - mientras separa (o analiza acordes), el job escribe `heartbeat_at` cada 2 s;
  - si deja de hacerlo durante 30 s, el vigilante termina el proceso si sigue vivo (solo si su línea de comandos contiene la carpeta de esa canción), marca el error, borra los archivos a medias, **libera el bloqueo** y **quita el job de la cola**;
  - lo revisan los workers en cada vuelta (como mucho cada 10 s) y las consultas de estado de la página.
- **Proceso colgado:** el job ya no espera a ciegas. Si audio-separator pasa 180 s sin escribir nada (`SEPARATOR_STALL_TIMEOUT`), lo detiene y marca "se colgó en N %". Los acordes usan 120 s (`CHORDS_STALL_TIMEOUT`).
- **Botón Cancelar** (con confirmación) para canciones en cola o procesando:
  - detiene el proceso **real** (árbol completo con `taskkill /T`) en menos de 1 s y borra la carpeta `work`, reintentando mientras Windows suelta los archivos;
  - conserva el original;
  - si el worker no responde en 8 s, la propia petición hace la limpieza;
  - nuevo estado **Cancelada**.
- **Reintentar** para canciones con error **o canceladas**. **Borrar** (con confirmación) para cualquier canción que no se esté separando; si se está separando, pide cancelarla primero.
- **GPU sin pisarse:** si hay una separación en marcha, los acordes se analizan con el **procesador** (5 s en vez de 3 s para 5 minutos) en lugar de esperar o compartir la GPU. El dispositivo usado queda en `chords_model`, por ejemplo "btc-large (CPU)".
- **Duplicados:** al subir un archivo con el mismo nombre y tamaño que otra canción tuya, la subida se para y pregunta: "Ya tienes «…». ¿La subes de todos modos?" con *Omitir* o *Subir de todos modos*. Las demás siguen subiéndose.
- **`iniciar.bat`:** usa `call php …`. Ahora, si un worker termina, la ventana lo reinicia en 5 s en vez de cerrarse.

**Verificado:**
- **89 tests** (10 nuevos). Entre ellos:
  - un proceso colgado real se detiene en 2,6 s;
  - el vigilante mata el proceso de la canción, pero no otro programa;
  - se quita el job correcto de la cola;
  - los acordes usan la CPU durante una separación.
- **En Edge, con los workers reales de `iniciar.bat`**, usando una copia de *lotus feet* de `D:\Pistas`:
  1. Subir y, al 29 %, **Cancelar**: en 1,4 s queda "Cancelada", **sin ningún proceso vivo** (antes había `cmd`, `audio-separator.exe` y 2 `python.exe`), la carpeta `work` borrada y el original conservado.
  2. **Reintentar**: "Lista" en 35 s, y los acordes analizados.
  3. Subir el mismo archivo: aparece el aviso de duplicado; *Omitir* no crea otra canción.
  4. **Borrar** con confirmación: desaparece con su carpeta.
- **Repetición del incidente:**
  1. Con una canción procesando al 27 % y otra en cola, se mató a la fuerza el worker de separación.
  2. A los **37 s** el vigilante marcó la primera como Error ("¿se cerró la ventana «1 SEPARACION»?").
  3. La segunda empezó sola y terminó.
  4. Quedaron 0 jobs y 0 bloqueos, la carpeta `work` borrada, y la ventana volvió a arrancar su worker.
- Las canciones de prueba se borraron después. La canción 12 queda como Error para que puedas reintentarla o borrarla, y la 13 está lista.

## Incidente 28/11/2026: el login se queda cargando al pulsar "Entrar" ✅ resuelto

**Diagnóstico:**
- **Servidor sano:** `laravel.log` sin errores, MySQL responde y no hay migraciones pendientes. `POST /login` contesta en 0,65 s con `302 → /dashboard` y crea la sesión.
- **El bloqueo estaba en el navegador:**
  - existía `public/hot` (creado por un `npm run dev` lanzado hoy a las 11:07), así que cada página cargaba su JavaScript desde el servidor de Vite (`http://[::1]:5173`);
  - ese servidor estaba **vivo pero colgado**: las peticiones tardaban de 10 a 30 s o no llegaban;
  - al pulsar "Entrar", el login funcionaba, pero la página no podía cargar el código del Panel (`dashboard.tsx`) y el botón se quedaba cargando.
- **Por qué Vite se colgó:** vigila todos los archivos del proyecto para recargar la página al cambiarlos, y eso incluía los dos entornos de Python:
  - `separador/`: 35 118 archivos;
  - `tools/acordes/.venv`: 29 094 archivos, añadido el 27/11 con el motor de acordes.

  Con unos 64 000 archivos vigilados, el proceso de Vite llegó a 900 MB de RAM y **68 000 manejadores abiertos**, y dejó de responder. Había, además, **dos** `npm run dev` abiertos (11:07 y 11:18), los dos en ese estado.

**Solución:**
- `vite.config.ts`: `server.watch.ignored` excluye `separador/`, `tools/`, `storage/`, `vendor/`, `referencias/` y `docs/`.
- Se borró el `public/hot` y se recompiló (`npm run build`). La web usa los archivos compilados y no depende de que `npm run dev` esté abierto.
- **Verificado en Edge:** el login carga en 0,8 s y "Entrar" lleva al Panel en 0,35 s, sin errores.

**Pendiente para ti:** cierra las dos ventanas de `npm run dev` que siguen abiertas: consumen memoria y ya no se usan. Si vuelves a necesitarlo para programar, ábrelo de nuevo: con la nueva configuración ya no vigila los entornos de Python.

## Fase 7 — Subida flexible: separar es opcional ✅

**Lo que ya había antes de empezar:**
- **Reconocedor de acordes completo:** motor BTC en `tools/acordes` con su propio entorno, cola `acordes`, tabla `chords`, análisis progresivo guardado en la BD, fila de acordes sincronizada, vista ampliada, hoja de acordes, edición y re-análisis.
- **Sugerencias de escalas:** **no existen**; nunca se implementaron. Este encargo no pedía crearlas, así que el mezclador muestra acordes y tonalidad, pero no escalas.
- **Subida flexible y carpetas:** no había nada empezado.

**Hecho:**
- **Modal de subida:**
  - lista de archivos;
  - botones grandes «Separar pistas» y «Solo subir»;
  - interruptor «Detectar acordes», que se inicia con la preferencia general;
  - casilla «Recordar y no volver a preguntar»;
  - Enter elige la opción por defecto y Esc cancela; usable solo con teclado, en móvil y en modo oscuro.
- **Interruptor general** «Detectar acordes automáticamente en canciones nuevas» en Canciones y en Preferencias. En Preferencias también está «Al subir canciones: Preguntar cada vez / Separar siempre / Solo subir siempre».
- **Separación y acordes son procesos independientes**, cada uno con su estado, progreso en vivo, Cancelar, Reintentar y vigilancia de trabajos colgados. Los acordes pedidos durante una separación la esperan (`waiting`) y usan las pistas separadas.
- **Acciones:**
  - por canción (menú ⋯ y mezclador): «Separar pistas», «Detectar acordes» y «Mejorar acordes con pistas separadas» (conserva las correcciones);
  - arriba de la lista: «Detectar acordes en las que no tienen».
- **Lista:** etiquetas «Separada» u «Original» y «Acordes · B menor», o el estado y el progreso del proceso en marcha, más los filtros Todas, Separadas, Solo original, Con acordes y Sin acordes.
- **Mezclador:**
  - una canción sin separar se abre con la pista «Original», sus acordes y un botón «Separar pistas»;
  - una separada muestra además la Original, oculta hasta pulsar «Mostrar la pista original para comparar»;
  - sin acordes, la fila muestra «Detectar acordes».
- **Migración:** las canciones existentes siguen separadas, con sus acordes como estaban (origen «pistas»), y ahora tienen su pista Original con su forma de onda.
- **Verificado:**
  - **101 tests** (12 nuevos en `FlexibleUploadTest`, y se adaptaron los que asumían que todo se separaba).
  - **En Edge, con los workers reales**, usando copias de canciones de `D:\Pistas`:
    1. **Solo subir sin acordes** (*Jingle Bell*):
       - el modal muestra el archivo y el foco en «Separar pistas»;
       - se apaga el interruptor y se elige «Solo subir»: la fila queda «Original», sin acordes;
       - el menú ⋯ ofrece «Separar pistas | Detectar acordes»;
       - **Detectar acordes**: «Acordes en cola» → «Acordes · E mayor»;
       - el mezclador abre una sola pista «Original», con 50 acordes y «Detectados sobre el audio original».
    2. **Separar pistas con acordes** (*Resident Evil Credits*), con **Enter**:
       - «En cola para separar · Acordes tras separar» → «Separando» → «Separada · Acordes 0 %» → «Separada · Acordes · C mayor»;
       - el mezclador abre Voz, Batería, Bajo, Guitarra, Piano y Otros, y con «Mostrar original» se añade Original, que carga y suena sincronizada.
    3. **Esc** cierra el modal sin subir nada.
    4. **Recordar** con «Solo subir» sin acordes:
       - la siguiente subida no muestra el modal;
       - aparece el aviso «Las subidas usan Solo subir, sin detectar acordes, sin preguntar. Cambiar en Configuración»;
       - en Preferencias, «Preguntar cada vez» → el modal vuelve a aparecer.
    5. Los filtros cuentan bien (11 = 8 separadas + 3 solo original; 8 con acordes + 3 sin acordes).
    6. Sin errores en la consola.
  - Las dos canciones de prueba sin acordes se borraron. *Jingle Bell (copia)* y *Resident Evil Credits (copia)* quedan como ejemplos de cada modo.
- **Fallo encontrado y corregido:** «U2 New Yea» (subida por ti a las 11:24) tenía «Error en acordes: se colgó, no avanzó en 120 s». El motor tardó más de 120 s en cargar torch en frío y el detector de cuelgues lo cortó. Ahora el motor avisa de su progreso durante la carga y el margen es de 300 s. Se volvió a analizar: B mayor.

## Fase 8 — Carpetas y edición rápida ✅

- **Carpetas por usuario:**
  - hasta 3 niveles, con color (8 colores) y nota;
  - árbol en la barra lateral, plegable y con contadores;
  - ruta del tipo «Metal › Satriani › Surfing» y «Sin carpeta»;
  - borrar una carpeta no borra canciones.
- **Arrastrar y soltar** (dnd-kit): una canción o varias a la vez, y carpetas para reordenarlas o meterlas dentro de otra, con el destino resaltado. «Mover a…» con buscador como alternativa.
- **Selección múltiple** (Ctrl/Mayús + clic, casillas y flechas) con barra de acciones: mover, separar, detectar acordes y borrar.
- **Edición en línea:** doble clic o F2 en canciones, carpetas, notas y pistas del mezclador (que se pueden renombrar conservando su tipo). «+ Carpeta» crea «Nueva carpeta» con el nombre seleccionado.
- **Menús contextuales** (clic derecho) en canciones y carpetas.
- **Guardado optimista, Deshacer** (aviso y Ctrl+Z) y papelera de 60 s para canciones y carpetas.
- **Atajos:** F2, Supr, Ctrl+A, Enter, Ctrl+Z, Esc, flechas y «?».
- **Búsqueda** en todas las carpetas (indica la carpeta de cada resultado). Filtros dentro de la carpeta abierta. Subir dentro de una carpeta la guarda ahí, y el modal permite cambiar el destino.
- **Verificado:**
  - **111 tests** (10 nuevos en `FoldersTest`):
    - mover canciones y carpetas;
    - ciclos y 4.º nivel rechazados;
    - borrar carpetas sin perder canciones y deshacer;
    - carpetas ajenas;
    - lotes, papelera y pistas renombradas.
  - **En Edge:**
    1. «+ Carpeta» crea «Nueva carpeta» seleccionada; se crearon Metal › Satriani › Surfing y Baladas.
    2. Arrastrar una canción a Metal (destino resaltado).
    3. Ctrl+clic en dos canciones: «2 seleccionadas»; se arrastran juntas a Satriani.
    4. Doble clic en un nombre → «Improvisación 2023» guardado; **Ctrl+Z** lo deshace.
    5. Arrastrar la carpeta Baladas dentro de Metal; arrastrar Metal dentro de Surfing se rechaza con un aviso claro.
    6. Borrar Satriani: la confirmación explica adónde van las canciones; las 2 canciones y Surfing pasan a Metal; «Deshacer» lo restaura todo.
    7. Buscar «satriani» encuentra 3 canciones en distintas carpetas.
    8. La ruta muestra «Canciones › Metal › Satriani»; «?» abre la ayuda de atajos.
    9. «Mover a…» desde el clic derecho: el foco va al buscador, «surf» deja solo «Metal › Satriani › Surfing» y Enter la mueve.
    10. Móvil (400 px) y modo oscuro correctos, sin errores en consola.
  - Las carpetas de prueba se borraron después: tu biblioteca quedó sin carpetas, como estaba.
- **Fallos encontrados y corregidos al probar:** soltar en la carpeta equivocada con la página desplazada (C5), página bloqueada tras borrar desde el menú contextual y foco robado al cerrar el menú (C12).

## Fase 9 — Canciones desde YouTube ✅

- **Motor `tools/youtube/`:** su propio `.venv` con yt-dlp 2026.11.23 + yt-dlp-ejs 0.8.0 + Deno 2.9.8 (todo desde PyPI) y `instalar.bat`. Descarga el mejor audio y lo convierte a **FLAC**.
- **Página Canciones:** campo «Pegar enlace de YouTube».
  - Un video muestra miniatura, título, canal y duración.
  - Una lista se lee **sin descargar nada**, con casillas, «Seleccionar todo» y «Ninguno».
  - Si el enlace trae video y lista, pregunta cuál quieres.
  - Después se usa el mismo modal de subida, que con una lista propone una carpeta nueva con su nombre.
- **Cola `descargas`** (ventana «3 DESCARGAS» de `iniciar.bat`): progreso en vivo, Cancelar, Reintentar y vigilancia de cuelgues. Al terminar, la canción sigue el flujo elegido.
- **Duplicados** por enlace, **errores claros** en español, ícono de YouTube con el enlace original, y actualización de yt-dlp con `php artisan youtube:actualizar` o con el botón de Configuración.
- **Verificado:**
  - **120 tests** (9 nuevos en `YoutubeTest`): validación estricta de enlaces (incluidos intentos de inyección), lectura de videos y listas, duplicados, importación en su cola, flujo después de la descarga, errores, reintentar, cancelar, vigilante y versión.
  - **Contra YouTube real**, en Edge y con los workers reales:
    1. Enlace de Vimeo → «Ese enlace no es de YouTube».
    2. *Me at the zoo* (0:19): vista previa en 2,8 s (miniatura, canal y duración). Con «Solo subir» y acordes: descargado en FLAC en unos 3 s y acordes analizados unos 6 s después. Ícono con su enlace de YouTube.
    3. Video + lista *Backing track reggae, blues, funk* (28 videos): pregunta cuál quieres. La lista se lee en unos 4 s sin descargar nada.
    4. Se eligieron solo 2 videos (3:07 y 3:27): el modal propuso la carpeta «Backing track reggae, blues, funk», se creó con las 2 canciones dentro y cada descarga tardó unos 13 s.
    5. Volver a pegar el mismo video: «Ya tienes esta canción: «Me at the zoo»», con Omitir.
    6. Los archivos son FLAC de 48 kHz estéreo. El mezclador abre la canción descargada.
    7. Configuración muestra «yt-dlp 2026.11.23 · Deno 2.9.8» y el botón «Actualizar yt-dlp» funciona.
    8. Renombrar una pista en el mezclador con doble clic («Guitarra» → «Guitarra Satriani») se mantiene al recargar; vaciar el nombre la devuelve a «Guitarra».
  - Las 3 canciones descargadas y su carpeta quedan en tu biblioteca como ejemplo; puedes borrarlas.

## Fase 10 — Exportar mezcla ✅

- **Botón «Exportar mezcla»** en la barra del mezclador. Genera un solo archivo con lo que se oye: mute/solo, volumen de cada pista y general, silencios programados con los mismos fundidos y la pista Original si está visible.
  - Formato **MP3 320 kbps**, **FLAC** o **WAV**.
  - **Canción completa o un tramo** (Desde/Hasta con botones «Ahora»).
  - **Nombre propuesto** («copia ballad - sin batería»).
  - **Mezclas rápidas** «Sin batería / guitarra / voz / bajo» (solo en canciones separadas).
  - Progreso por fases (mezclando → enviando → codificando), **Cancelar** y **descarga automática**.
- **Sin saturación:** si el pico pasa de 0,98, se baja toda la mezcla por igual. La lista indica cuántos dB se bajaron.
- **Mezclas guardadas:** «Guardar esta mezcla» con nombre editable en línea. Cada mezcla se puede **Cargar**, **Exportar** o borrar.
- **Archivos exportados:** se guardan en la carpeta de audios (fuera de git) para volver a descargarlos o borrarlos. Se muestra el espacio total que ocupan.
- **Seguridad:** todo pasa por la policy de la canción. Las pistas de una mezcla tienen que ser de esa canción, y el servidor solo pasa a FFmpeg un WAV válido.
- **Verificado:**
  - **123 tests PHP** (3 nuevos en `MixExportTest`): codificar MP3/FLAC/WAV de verdad con FFmpeg, nombre al descargar, WAV inválido, otro usuario y validación de mezclas.
  - **14 tests JS** (vitest, `export.test.ts`): qué pistas entran (mute, solo, Original oculta, volumen 0), volúmenes, silencios unidos y recortados al tramo, nombres, anti-saturación y el codificador WAV.
  - **En Edge:**
    1. «copia ballad» → «Sin batería» en MP3. Descarga automática de «copia ballad - sin batería.mp3» en 4,3 s (10,4 MB, 320 kbps, 4:20), con la batería silenciada en el mezclador.
    2. «Jingle Bell (copia)»: silencio de 1:00 a 1:05 y tramo 0:55–1:10 en WAV («Jingle Bell (copia) - original (0.55-1.10).wav», 15 s, 48 kHz). Medido con FFmpeg: 0–5 s a −15 dB RMS, **5–10 s a −124 dB** (silencio digital) y 10–15 s a −16 dB. El silencio se respeta.
    3. Guardar la mezcla, renombrarla «Práctica sin batería», recargar la página (sigue en la lista) y **Cargar** devuelve el mute de la batería.
    4. Panel en tema oscuro y a 400 px de ancho, sin errores en la consola.
  - Las canciones de prueba quedaron como estaban; las mezclas y los archivos de prueba se borraron.

## Fase 11 — Instalación en otra PC ✅

- **`README.md` en la raíz** para principiantes: requisitos con enlaces oficiales, instalación rápida con `instalar.bat` e instalación paso a paso, todas las variables del `.env`, límites de Herd, cómo arrancar, cómo actualizar y solución de problemas. La guía de uso pasó a `docs/USO.md`.
- **`instalar.bat` → `instalar.ps1`:** comprueba los requisitos, crea el `.env` y la APP_KEY, prueba MySQL, instala Composer y npm y compila. Crea los tres entornos de Python (separador, acordes y YouTube) con torch para CUDA 12.8 o para procesador, y ejecuta migraciones y el usuario demo. Si un paso falla, se detiene y explica en español cómo resolverlo. Se puede volver a ejecutar.
- **`tools/separador`** dentro del repositorio, con sus `requirements` (sin torch) y `constraints.txt`. Tu instalación sigue usando la carpeta `separador` original a través del `.env`.
- **Usuario demo** `demo@acr.test` / `demo12345`, solo con `APP_ENV=local`.
- **Prueba de instalación limpia** (clon nuevo en una carpeta temporal y base de datos `audio_prueba`, siguiendo el README). Encontró **dos fallos, ya corregidos**:
  1. La APP_KEY se generaba con `php artisan key:generate` antes de `composer install`, y fallaba porque aún no existía `vendor/`. Ahora la genera el propio instalador, y el README pone `composer install` primero.
  2. **torch se cambiaba por una versión sin CUDA** al instalar audio-separator (decisión I14). Sin la corrección, la separación habría ido por el procesador en la otra PC sin ningún aviso.
- **Resultado final de la prueba:**
  - El instalador terminó con código 0, con separador y acordes en `torch 2.11.0+cu128 GPU`, YouTube con yt-dlp y Deno, migraciones y usuario demo.
  - Con el usuario demo: subir un WAV de prueba eligiendo «Separar pistas».
  - El worker lo separó en la GPU en 34 s (6 pistas). Los acordes dieron «A mayor», que es correcto: el WAV es un acorde La–Do#–Mi.
  - El mezclador abrió las 6 pistas sin errores en la consola.
  - Al terminar se borraron la carpeta temporal y la base de datos `audio_prueba`.
- **Nota:** como Herd Desktop no estaba abierto durante la prueba, el clon se sirvió con el servidor de PHP (`php -S`, el mismo PHP de Herd) en vez de `herd link`. El README sigue usando Herd.
- **129 tests PHP** en total (6 nuevos: `SeparatorSetupTest` y `DemoUserSeederTest`).

## Fase 12 — Guitarra solista y rítmica ✅

- **`tools/separador/guitarras.py`** (línea de comandos):
  - Paso 1: las guitarras con el modelo de becruily, o reutilizando la pista de htdemucs_6s.
  - Paso 2: solista y rítmica con el modelo de listra92, o por paneo (mid/side).
  - Usa la GPU con fp16, por trozos con solapamiento. Sale WAV float32, 24 bits o FLAC.
  - Decisiones G1–G6.
- **Web:**
  - Preferencia *Separar guitarra solista y rítmica*.
  - Botón **Dividir guitarra** en el mezclador para canciones ya separadas, con estado en vivo y Cancelar.
  - Trabajo `SplitGuitars` que reemplaza solo la pista de guitarra (G7).
  - Pistas «Rítmica» y «Solista» y la mezcla rápida *Sin guitarra solista* (G8).
- **Compatibilidad verificada:** los `.yaml` de becruily y listra92 tienen los mismos `dim`, `depth`, bandas y STFT que acepta el `MelBandRoformer` de audio-separator 0.48.0. Pero esa versión ignoraba `mlp_expansion_factor`, y 300 de los 636 pesos no encajaban. Se avisó antes de corregirlo. Con la corrección cargan los 636 en modo estricto. Ambos checkpoints coinciden con el SHA-256 de Hugging Face.
- **Prueba con «Hotel California»** (6:31, rítmicas y un solo final muy claro), en la RTX 5060 Ti (CUDA, fp16):

  | Versión | Paso 1 | Paso 2 | Total | VRAM |
  |---|---|---|---|---|
  | becruily (por defecto) | 42,7 s | 46,3 s | **91 s** | 0,9 GB |
  | htdemucs (reutiliza su guitarra) | — | 48,1 s | **55 s** | 0,6 GB |

  (Medidos con lote 1. Con el lote 4 por defecto, el paso de listra92 baja a 42 s.)

  - Energía por tramos, versión becruily: en la intro y las estrofas (0:00–1:20) la rítmica está 7–11 dB por encima de la solista. En el solo final (4:20–6:20) la solista está 5–8 dB por encima.
  - La versión htdemucs da un resultado parecido en el solo (+5 a +8 dB), pero separa un poco menos en las estrofas (−3,5 a −7,6 dB).
  - Solista + rítmica = guitarras (error 3·10⁻⁸).
- **Prueba de punta a punta en la instalación limpia** (usuario demo, servidor de PHP):
  - Subir «Hotel California» y separarla: 37 s, 6 pistas. Acordes en **B menor**, correcto.
  - **Dividir guitarra** desde el mezclador. Los modelos se descargaron solos (45 MB + 337 MB, SHA-256 correcto). En total tardó 2 min 20 s con la descarga.
  - Quedaron *Voz, Batería, Bajo, Rítmica, Solista, Piano, Otros*.
  - En la canción corta, **por paneo**: «en cola» → lista en 2 s.
  - Mezclador revisado en tema claro y oscuro y a 400 px, sin errores en la consola.
- **137 tests PHP** (8 nuevos en `GuitarSplitTest`, con un `guitarras.py` falso en PHP):
  - solo se reemplaza la guitarra y se conservan los ajustes de las demás pistas;
  - si falla, queda la guitarra entera;
  - cancelar;
  - los argumentos de cada opción;
  - el Python por defecto;
  - la preferencia;
  - que la separación encola la división;
  - los endpoints, solo para el dueño.
- **14 tests JS** sin cambios.
- **Archivos para comparar** las dos versiones, en `storage\app\comparacion-guitarras\becruily` y `\htdemucs` (fuera de git; WAV de 24 bits): «Hotel California - guitar_lead / guitar_rhythm / guitar.wav». Se generaron sobre una copia: no se modificó ninguna canción de tu biblioteca. Puedes borrar la carpeta cuando termines de comparar (unos 600 MB).

## Fase 13 — Subir el volumen: ganancia, LUFS y limitador ✅

- **`tools/separador/volumen.py`** (solo numpy, scipy y soundfile; sin dependencias nuevas, V1):
  - medición de sonoridad BS.1770 (integrada, momentánea y de corto plazo) y de pico real con x4;
  - `--gain-lead`, `--gain-rhythm`, `--gain PISTA=DB` y `--lufs` (la ganancia se suma al objetivo);
  - limitador de pico real a −1 dBTP (`--techo`), sin recortar, con comprobación final x16 cerca de los picos;
  - `--medir` solo mide; salida WAV float32 o `--pcm24`.
- **`guitarras.py`** acepta las mismas opciones: aplica el volumen a la solista y a la rítmica antes de guardarlas. Sin esas opciones hace lo mismo que antes.
- **Mezclador web:** cada pista sube hasta **+12 dB** (la segunda mitad del deslizador, en dB y en ámbar). Con refuerzo actúa un limitador en el reproductor y la exportación queda en −1 dBTP (V7, V8). Las mezclas guardadas indican «refuerzo en N pistas».
- **Corrección de carga de los modelos** reforzada para futuras versiones de audio-separator, con su test (G9).

**Validación contra EBU Tech 3341** (señales sintetizadas tal como las define el documento; tolerancia de sonoridad ±0,1 LU, de pico real +0,2/−0,4 dB):

| Señal | Esperado | Medido |
|---|---|---|
| Caso 1 (−23 dBFS), I / M / S, 48 kHz | −23,0 LUFS | −22,993 |
| Caso 2 (−33 dBFS), I | −33,0 LUFS | −32,993 |
| Caso 3 (−36/−23/−36), I | −23,0 LUFS | −23,014 |
| Caso 4 (con −72 dBFS), I | −23,0 LUFS | −23,014 |
| Caso 5 (−26/−20/−26), I | −23,0 LUFS | −22,979 |
| Casos 1–5 a 44,1 kHz | igual | −22,991 / −32,991 / −23,011 / −23,011 / −22,976 |
| Caso 6 (5.0 canales), I | −23,0 LUFS | −23,016 |
| Caso 9, S mín. y máx. tras 3 s | −23,0 LUFS | −22,986 / −22,986 |
| Caso 10, S máx. (peor de 20) | −23,0 LUFS | −22,993 |
| Caso 12, M mín. y máx. tras 1 s | −23,0 LUFS | −22,960 / −22,960 |
| Caso 13, M máx. (peor de 20) | −23,0 LUFS | −22,994 |
| Calibración 1 kHz −18 dBFS | −18,0 LUFS | −17,993 |
| Caso 15 (fs/4, 0°) | −6,0 dBTP | −6,021 (pico de muestra −6,02) |
| Caso 16 (fs/4, 45°) | −6,0 dBTP | −6,019 (pico de muestra **−9,03**) |
| Caso 17 (fs/6, 60°) | −6,0 dBTP | −6,020 (pico de muestra −7,27) |
| Caso 18 (fs/8, 67,5°) | −6,0 dBTP | −6,020 (pico de muestra −6,71) |
| Caso 19 (fs/4, 45°, 1,41) | +3,0 dBTP | +2,986 (pico de muestra −0,03) |
| Casos 20–23 (desfases 0–3) | 0,0 dBTP | −0,132 / −0,130 / −0,133 / −0,130 |

- Una amplitud de 0,5 son −6,021 dBFS exactos: en los casos 15–19 el error real es de 0,000–0,014 dB.
- En los casos 20–23 los cuatro desfases dan lo mismo, y el desfase 0 coincide con su pico de muestra (−0,13): la diferencia con 0,0 viene del filtro con que sinteticé la señal, no de la medición.
- Casos 7 y 8: son grabaciones reales que la EBU distribuye en un ZIP, y su web devolvió 403 (prohibido) a la descarga. No se pudieron probar.
- **Comparación con pyloudnorm 0.2.0** (instalado en un entorno temporal aparte, no en el del separador): con su filtro exacto (`DeMan`) la diferencia es **0,000 LU** en todas las señales; con su filtro por defecto, +0,04 LU (es una aproximación del filtro K). Casos 1, 3, 5 y ruido rosa con golpes, a 48 y 44,1 kHz.
- Los casos 15–19 también se comprueban en el limitador del navegador (TypeScript).

**Prueba con «Hotel California»** (6:31) en la RTX 5060 Ti:

| Prueba | Resultado (verificado aparte con pyloudnorm y con x16 en toda la pista) | Tiempo |
|---|---|---|
| `guitarras.py … --pcm24 --gain-lead 6 --gain-rhythm 3` | Solista −16,46 → −10,56 LUFS, pico real −1,00 dBTP (el limitador bajó hasta 2,3 dB). Rítmica −24,04 → −21,04 LUFS, −3,61 dBTP (no hizo falta limitar). WAV 24 bits, ninguna muestra a 0 dBFS | 106,6 s en total: guitarras 37,8 s y solista/rítmica 41,7 s en **CUDA con fp16**; volumen 25,8 s en el **procesador** |
| `volumen.py` solista y rítmica `--lufs -14` | −14,00 y −14,02 LUFS; picos −2,26 y −1,00 dBTP (la rítmica necesitó +10,2 dB y el limitador bajó hasta 4,7 dB). WAV float32 | 38,4 s las dos pistas (procesador) |

- **Tests:** 27 de Python (`python -m unittest discover -s tools/separador/tests`, 23 de volumen y 4 de carga de modelos), **138 PHP** (refuerzo de hasta +12 dB aceptado y más de +12 rechazado) y **30 JS** (16 nuevos: deslizador, compresor, pico real, limitador y exportación).
- **Compresor del navegador medido en Chrome 158** con OfflineAudioContext: apagado, la salida es idéntica a la entrada (solo 6 ms de retardo); encendido, +12 dB salen a −1,01 dBFS y +18 dB a −0,77.

## Memoria insuficiente y revisión de failed_jobs ✅

- **Reintento por falta de memoria** en la separación y en la división de la guitarra (decisiones M1–M3). Si falla dos veces: «Memoria insuficiente: cierra otros programas … y pulsa Reintentar». Se ve en la lista de canciones (con *Reintentar*) y en el recuadro de la guitarra del mezclador.
- **6 tests** (`GpuMemoryTest`, con procesos falsos que imprimen la salida real de CUDA): reconoce los mensajes, un fallo y luego bien (2 ejecuciones, canción lista), dos fallos (mensaje claro, el log conserva el detalle, *Reintentar* funciona), otros errores no se reintentan (1 ejecución), y lo mismo para la guitarra (la guitarra entera se queda). **144 tests PHP.**
- **`failed_jobs`:** la única fila es una separación del 27/11 a las 02:15 de la canción con id 14. Falló al **borrar su carpeta temporal `1/14/work`**: Windows la tenía bloqueada (`UnableToDeleteDirectory`). Es el incidente del 27/11 y ya está corregido: ahora se borra con `QueueWatchdog::deleteDirectory`, que reintenta unos segundos y nunca lanza ese error. **No se puede reintentar:** esa canción se borró después (no está en la papelera ni quedan archivos, pistas o acordes). La fila **sigue en la tabla**; se puede quitar con `php artisan queue:forget e041728f-f0ca-45cc-a8fa-44619f9a32a8`.
- **Limitador exacto con AudioWorklet:** no se hizo. La app se abre en `http://acr_audio.test`, que no es un contexto seguro (sí lo serían `http://localhost` o `https://`), así que queda el compresor del navegador (V8).

## Trabajos «colgados»: diagnóstico y recuperación ✅

- **Causa del «se queda en Separando las pistas»:** el mezclador no consultaba el estado y había que recargarlo; al cerrar las ventanas para «desbloquearlo» se cortaba la división de la guitarra. Datos en DECISIONES H1–H10.
  - «The crush of love» (#46): separada en 25 s, acordes listos a las 22:48:53, ventanas reabiertas a las 22:49:51 y guitarra hecha a las 22:51:25.
  - «Nirvana – Breed» era la #45 y ya está borrada (sin fila ni carpeta).
  - `laravel.log` vacío desde el 28/11 y ningún proceso huérfano.
- **Cambios:**
  - el mezclador se actualiza solo (posición en la cola, % y recarga al terminar);
  - el vigilante mata las divisiones de guitarra sin latido;
  - `php artisan audio:recuperar` al arrancar cada worker;
  - edición rápida desactivada en las tres ventanas;
  - los workers se reinician solos si cambia el código;
  - el log se limita también al terminar el proceso.
- **Tests:** 18 nuevos, **162 PHP** en total.
  - `HungJobsTest` (6): separación y guitarra colgadas, que se matan de verdad (se comprueba el PID); vigilante de la guitarra con un Python real; separación y guitarra con 24 y 16 MB de salida por las dos salidas a la vez.
  - `QueueRecoveryTest` (12): reanudar una vez y después error claro, trabajos vivos intactos, trabajos reservados por un worker muerto, guitarra nunca encolada, acordes, descargas, la orden, el estado de una sola canción y el reinicio por código nuevo.
- **Edición rápida comprobada** en una consola clásica (conhost) con una copia de `iniciar.bat`: el worker arranca con QuickEdit desactivado.
- `php artisan audio:recuperar` en la base real: «ninguno» (no había nada a medias).

## Dispositivo en el log de cada trabajo ✅

- «Ver log» muestra al principio de cada parte, por ejemplo, `Dispositivo: cuda · torch 2.11.0+cu128` (separación), `Dispositivo: cuda (NVIDIA GeForce RTX 5060 Ti) con fp16 · torch 2.11.0+cu128` (guitarra) y `=== Acordes (btc-large (GPU)) ===` seguido de su dispositivo (decisión H11).
- **La separación desde la cola usa CUDA.** La #46, lanzada por el worker, escribió «PyTorch Version: 2.11.0+cu128» y «CUDA is available in Torch, setting Torch device to CUDA», y tardó 25 s. El motor de acordes real, probado con las pistas de la #46, emite `{"device": "cuda", "torch": "2.11.0+cu128", "gpu": "NVIDIA GeForce RTX 5060 Ti"}`.
- `failed_jobs` vacía (`php artisan queue:forget e041728f-…`).
- **165 tests PHP** (3 nuevos en `DeviceInfoTest`, con la salida real de audio-separator).

## Fase A — Pistas en FLAC de 16 bits ✅

- El trabajo interno va en WAV y las pistas finales se guardan en **FLAC de 16 bits sin dither**. Los originales siguen igual (decisiones A1–A6).
- **Conversión de las existentes** (`php artisan audio:flac16`):
  - 153 pistas, de las que 48 ya eran de 16 bits.
  - **105 convertidas: 1.673,5 → 1.478,4 MB, se recuperaron 195,2 MB**, en 214 s.
  - La carpeta de audios pasa de 3.490 a 3.294 MB.
  - Se ahorra poco porque las pistas de htdemucs ya eran de 16 bits efectivos (A5). Donde más se gana es en solista y rítmica: 37,5 → 16,9 MB.
- **Verificado:**
  - las 7 pistas de «Pink Floyd – Time» se decodifican sin errores;
  - audio-separator real en modo WAV (20 s de la #46, CUDA): las 6 pistas, codificadas a FLAC de 16 bits (por ejemplo, 5.168 KB → 401 KB la voz).
- **170 tests PHP** (5 nuevos en `StemFlacTest`, con FFmpeg real):
  - codificar a 16 bits;
  - el silencio sigue siendo silencio exacto (sin dither);
  - un error no toca el archivo anterior;
  - separación y guitarra en WAV → FLAC de 16 bits;
  - `SEPARATOR_OUTPUT_FORMAT=WAV`;
  - la orden, que salta las canciones en proceso y no toca los originales.
- **Disco:** D: es un **disco duro** USB externo (TOSHIBA EXTERNAL_USB): 8,2 ms por lectura aleatoria de 4 KB, frente a 0,06 ms de C:, que es un SSD NVMe (Kingston).

## Fase B — Importar listas de YouTube ✅

- Lo que ya había: leer la lista sin descargar, casillas, saltar las que ya tienes, elegir la carpeta y seguir aunque alguna falle.
- **Nuevo** (decisiones B1–B6):
  - panel de avance por lista: «12 de 50», barra, la canción que se descarga y su %, cuántas fallaron;
  - **Pausar / Reanudar** (las pendientes salen de la cola y vuelven en su orden) y **Cancelar pendientes**;
  - **8 s entre descargas** (`YOUTUBE_DELAY`);
  - límite de 200 → **1000** videos (`YOUTUBE_MAX_BATCH`);
  - estado «Descarga en pausa» en cada canción, que también se puede cancelar sola.
- Migración `youtube_imports` + `songs.youtube_import_id` (solo añade, no cambia datos).
- **176 tests PHP** (6 nuevos en `YoutubePlaylistTest`): el lote y quién lo ve, el límite, pausar/reanudar en orden (y que la recuperación no encola las pausadas), cancelar pendientes y cerrar el resumen, la espera de 2 s medida, y que un error no detiene al resto.

## Reproducción continua entre canciones ✅

- Al terminar una canción empieza sola la siguiente de la carpeta, con aleatorio, repetir (lista / una), crossfade 0–12 s (0 = corte exacto) y ⏮ / ⏭ (decisiones R1–R8).
- Cada canción con su mezcla; «mantener mi mezcla» opcional. Precarga 20 s antes y el mezclador adopta la siguiente sin cortar el audio. Limitador sobre la suma en el crossfade.
- **Tests:** 2 PHP nuevos (`ContinuousPlaybackTest`: la lista de la carpeta y su orden, datos de precarga solo del dueño) y 11 de JS (`continuous.test.ts`: ajustes, orden y aleatorio, mezcla heredada, curva de igual potencia, limitador con dos canciones y detección del final real). 178 PHP y 41 JS en total.
- **No probado aún en un navegador** (el audio en vivo no se puede automatizar aquí).

## Fase D — Reproducir carpeta como lista ✅

- Clic derecho en una carpeta → «Reproducir todo» / «Reproducir en aleatorio» (decisión R8), sobre la reproducción continua.
- Crossfade de video entre canciones (R9).
- **Tests JS:** 4 nuevos (`video-handoff.test.ts`). 51 JS en total.

## Video de YouTube sincronizado ✅

- Descarga del video sin audio (720p, `YOUTUBE_VIDEO` / `YOUTUBE_VIDEO_QUALITY`), visor sincronizado en el mezclador con ocultar y pantalla completa, reintento, comando `youtube:videos [--simular]` y recuperación (decisiones V1–V6). Funciona con la reproducción continua (cada página lleva su video).
- Mezclador en una sola pantalla (1920×1080): video pequeño/mediano a la derecha de las pistas (arriba y ≤25 % de alto en pantallas angostas), flotante arrastrable a una esquina; la lista pasa a un panel lateral «Lista (n de N)» y los ajustes de la reproducción continua a una línea en la barra de transporte con menú ⚙; filas de pistas más compactas.
- Corte del final por canción (todas las pistas a la vez) con fundido de salida: botón «Cortar el final aquí», marca ✂ arrastrable en la regla, se guarda con la canción y las mezclas, se respeta al exportar y en la reproducción continua (E1–E4).
- Zonas activas (lo contrario de los silencios) con modo por pista, Shift + arrastrar, interruptor para apagarlas y mover/redimensionar silencios y zonas (Z1–Z5); botón ▶ sobre el video (clic = reproducir/pausar, doble clic = pantalla completa).
- **Espacio estimado** (`--simular`, tamaños reales de YouTube): **290,4 MB para las 25 canciones** (105,4 min). Algunas no tienen 720p en H.264 y bajan a 480p o menos.
- **Tests:** 6 PHP (`YoutubeVideoTest`) y 6 JS (`video-sync.test.ts`). 184 PHP y 47 JS en total.
- No probado aún en un navegador ni con una descarga real de video.

## Afinación y cambio de tono ✅

**Versión simplificada (20/12/2026)**, que reemplaza la transposición por pistas con rubberband:

- **Cambio de tono en el navegador**, en tiempo real, sobre la canción completa (después de mezclar las pistas), con el núcleo de SoundTouch (`@soundtouchjs/core` 2.1.1, MPL-2.0) en un AudioWorklet propio:
  - `realtime-shifter.ts`: etapas en orden fijo y colchón de audio con ajuste mínimo del tempo, así no se corta;
  - `pitch-processor.ts`: el AudioWorklet;
  - `pitch-shift.ts` (`PitchStage`): camino directo o SoundTouch, y exportación.
- **Panel «Tono»** en la página:
  - −12 a +12 semitonos y ±50 cents, al instante y sin guardar;
  - **Corregir a 440** con la afinación medida, y **Reset**;
  - la tonalidad y los acordes se muestran transpuestos, con el aviso de medio tono abajo.
- **Exportar mezcla** aplica el mismo cambio de tono a la mezcla renderizada y la realinea con una calibración.
- **Detección de la afinación** (se mantiene):
  - `tools/afinacion/afinacion.py detectar`;
  - `TuningDetector`, el trabajo `DetectTuning` (cola «acordes») y `TuningController`;
  - los acordes reciben `--afinacion` cuando la desviación pasa de ±5 cents.
- **Se quitó:**
  - `TransposeSong`, `PitchEngine`, `PitchController`, la caché `tono/` y la descarga en ZIP;
  - pyrubberband y rubberband;
  - en la base de datos, las columnas `pitch_*` se reemplazan por `tuning_status`, `tuning_error` y `tuning_pid` (migración `simplify_pitch_to_tuning`).
- **Demucs se mantiene:** la separación de pistas es del proyecto y los acordes usan las pistas separadas.
- **Tests:**
  - Python: 4 (`tools/afinacion/tests`);
  - PHP: 6 (`TuningTest`);
  - JS: 24 de `pitch-shift.test.ts`, entre ellos:
    - mover el control durante 12 s con bloques de 128 muestras como el navegador, sin cortes ni saltos;
    - el retardo se mantiene durante 60 s (la velocidad no cambia);
    - La +3 = Do con la misma duración;
    - alineación al exportar.
- **No probado aún de oído** en un navegador.

## Problemas conocidos / pendientes

- **Volumen:**
  - **El limitador del reproductor es aproximado** (el compresor del navegador): con refuerzos grandes los picos pueden quedar algo por encima de −1 dB, aunque no satura. El archivo exportado sí queda en −1 dBTP exacto.
  - **Refuerzo y limitador cambian el sonido:** con +12 dB en una pista fuerte, el limitador puede bajar los picos varios dB. Para practicar suele bastar con +3 a +6 dB.
  - **El volumen se calcula en el procesador** (unos 13–19 s por pista de 6,5 min), no en la GPU.
  - **Un fallo puntual de la GPU** («Memory allocation failure») ocurrió una vez con solo 4,9 GB de RAM libre en el sistema. Al repetir funcionó. Desde la web ahora se reintenta solo una vez y, si se repite, la canción muestra «Memoria insuficiente…» (M1). Desde la línea de comandos, cierra programas o usa `--lote 1`.
- **Guitarra solista / rítmica:**
  - **Calidad:** el modelo de listra92 tiene un SDR de 3,2 dB según su autor, bastante más bajo que los de voz o batería. Donde las dos guitarras tocan parecido, algo de una se oye en la otra.
  - **Por paneo:** solo funciona si la mezcla abre las rítmicas a los lados. Si todo va al centro, la «rítmica» queda casi vacía.
  - **Deshacer:** para volver a la guitarra entera hay que volver a separar la canción.
  - **Avisos en el log:** los `FutureWarning` de `rotary_embedding_torch` (`torch.cuda.amp.autocast`) vienen de esa librería y no afectan.
- **Exportar mezcla usa la memoria del navegador:** la mezcla se renderiza en la RAM (unos 90 MB más para 4–5 minutos) y se envía como WAV. El máximo es unos 21 minutos por exportación, por el límite de subida de 250 MB. Para algo más largo, exporta por tramos.
- **YouTube cambia a menudo.** Si las descargas empiezan a fallar con «yt-dlp parece desactualizado», pulsa «Actualizar yt-dlp» en Configuración.
- **Las miniaturas se cargan desde los servidores de imágenes de YouTube** (no se guardan en el PC).
- **Arrastrar con el teclado** (Espacio sobre una fila y flechas) usa la detección estándar de dnd-kit y es menos precisa que con el ratón. Para teclado es más cómodo «Mover a…».
- **El primer análisis de acordes tras encender el PC es lento**: Windows tiene que leer torch (unos 3 GB) del disco. Se midieron 34 s en una canción que después tarda 6 s.
- **No hay sugerencias de escalas** (nunca se implementaron).

- **Cerrar las ventanas de `iniciar.bat` a mitad de un trabajo** ya no deja nada a medias. El vigilante lo marca en 30–90 s y, al volver a abrirlas, `audio:recuperar` lo reanuda una vez. Aun así se pierde lo que llevaba hecho ese paso.
- Al subir un duplicado, la consola del navegador muestra "409 (Conflict)": es la respuesta esperada del aviso, no un error.

- **Acordes que aparecen "progresivamente": en la práctica, casi de golpe.** El motor sí los entrega por bloques y Laravel los guarda uno a uno. Pero el análisis en la GPU dura unos 3 s, después de 3–4 s de arranque de Python, y la página consulta cada 2 s. Por eso se ven 1 o 2 estados intermedios ("Analizando… 8 %" y luego casi todos los acordes) y no un goteo lento.
- **Power chords (sin tercera)**, típicos del rock y el metal: el modelo duda entre mayor y menor (B o Bm). En el tema de metal en Si menor, el 84 % del tiempo quedó en acordes de la tonalidad. Se puede corregir a mano.
- **Tonalidad relativa:** entre una tonalidad mayor y su relativa menor (C mayor / A menor) se decide por el acorde que más suena y por cómo empieza y termina la canción. Puede equivocarse en canciones ambiguas. Mientras se analiza, la tonalidad puede cambiar ("provisional").
- **Corregir un acorde cambia su nombre, no sus tiempos.** Para mover dónde empieza o termina habría que añadir una función de edición de tiempos.
- **Acordes muy cortos** en la vista ampliada pueden mostrar el nombre cortado (por ejemplo "Esu" por Esus4). El nombre completo aparece al pasar el ratón y en la hoja de acordes.
- **madmom no se pudo instalar en Windows** porque necesita el compilador de Visual Studio. Se evaluó importando su código sin los 3 módulos compilados, que no se usan para acordes. No se usa en la app.
- **Espacio en disco:** el motor de acordes tiene su propio torch con CUDA (unos 4,5 GB en `tools/acordes/.venv`), aparte del del separador. Es el precio de mantener los dos entornos separados, como se pidió.
- **La separación tarda unos 4 s más** que antes, por el cálculo de las ondas (unos 0,6 s por pista).

- **Avisos de onnxruntime en el log** (`Failed to load cublas64_13.dll`, "onnxruntime-gpu is built with CUDA 13.x"): vienen del entorno de audio-separator. No afectan, porque `htdemucs_6s` usa PyTorch con CUDA 12.8, que funciona. Solo importarían con modelos ONNX (MDX). No se toca porque está en la carpeta `separador`.
- **Tras actualizar el código PHP** los workers se reinician solos (H8). Si cambia `iniciar.bat`, hay que cerrar las tres ventanas y volver a abrirlo: `cmd.exe` lee el `.bat` mientras lo ejecuta.
- **En esta PC solo hay un modelo disponible** (`htdemucs_6s.yaml`), porque `SEPARATOR_MODELS_DIR` apunta a la carpeta `separador` original y es el único descargado ahí. La app nunca escribe en una carpeta externa. Para usar otro (`htdemucs_ft.yaml`, `htdemucs.yaml`), descárgalo tú con audio-separator en esa carpeta y aparecerá solo en Preferencias. En una instalación nueva (`tools/separador`) los modelos se descargan solos la primera vez (decisión I3).
- **Servidor de desarrollo de Vite (`npm run dev`):** para uso diario no hace falta, basta con `npm run build`. Mientras existe el archivo `public/hot`, la web carga su código desde ese servidor. Si el servidor está cerrado o colgado, la web sale en blanco o el login se queda cargando: borra `public/hot` (ver el incidente del 28/11/2026).
- **Memoria del mezclador:** Web Audio guarda las pistas decodificadas en la RAM del navegador. Son unos 90 MB por pista para una canción de 4–5 minutos, así que unos 550 MB para 6 pistas. Con canciones muy largas (más de 20 minutos) el navegador podría quedarse sin memoria. Pasaba igual con el `mezclador.html` original.

- **No se pudo crear `D:\backups`.** La raíz `D:\` solo permite escribir a Administradores, y no se ejecutan comandos elevados. Siguen en su sitio:
  - `D:\github\_backup_git_ACR_audio` (historial git antiguo)
  - Restos de la app vieja, ignorados por git: `public/uploads`, `public/resource`, `public/imageusers`, `public/attachments`, `public/assets/` (solo `NuGet.exe`) y `certs/`

  Para moverlos, abre **PowerShell como Administrador** y ejecuta:
  ```powershell
  New-Item -ItemType Directory -Force D:\backups\acr_audio_restos_app_citas\public | Out-Null
  Move-Item D:\github\_backup_git_ACR_audio D:\backups\_backup_git_ACR_audio
  cd D:\github\ACR_audio
  foreach ($p in 'uploads','resource','imageusers','attachments','assets') { if (Test-Path "public\$p") { Move-Item "public\$p" "D:\backups\acr_audio_restos_app_citas\public\$p" } }
  if (Test-Path certs) { Move-Item certs D:\backups\acr_audio_restos_app_citas\certs }
  ```
