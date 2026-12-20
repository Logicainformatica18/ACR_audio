# ACR Audio

Aplicación web que se instala **en tu propio PC con Windows** para practicar música con tus canciones:

- **Sube canciones** (MP3, WAV, FLAC, M4A u OGG) o **tráelas desde YouTube** pegando un enlace de un video o de una lista.
- **Separa las pistas con IA**: voz, batería, bajo, guitarra, piano y otros (modelo `htdemucs_6s`).
- **Divide la guitarra en solista y rítmica** (modelos Mel-Band Roformer de becruily y listra92), por ejemplo para tocar el solo encima de la canción.
- **Detecta los acordes** y la tonalidad, y los muestra sincronizados mientras suena la canción. Puedes corregirlos a mano.
- **Mezclador**: silenciar (M), dejar sola (S), bajar o **subir hasta +12 dB** cada pista (con limitador, sin saturar), y programar silencios por tiempo. Todo se guarda solo.
- **Exporta la mezcla** que estás oyendo a MP3, FLAC o WAV, por ejemplo «Mi canción - sin batería.mp3».
- **Carpetas**, arrastrar y soltar, renombrar en el sitio y deshacer.

Todo funciona en local: tus audios no salen de tu PC (solo se conecta a internet para descargar de YouTube). Cada usuario ve solo sus canciones.

![Mezclador de ACR Audio con las pistas separadas y los acordes](docs/img/mezclador.png)

---

## Contenido

1. [Qué necesitas](#1-qué-necesitas)
2. [Instalación rápida (instalar.bat)](#2-instalación-rápida)
3. [Instalación manual, paso a paso](#3-instalación-manual-paso-a-paso)
4. [Configuración del .env](#4-configuración-del-env)
5. [Ajustes de Herd para subir archivos grandes](#5-ajustes-de-herd-para-subir-archivos-grandes)
6. [Cómo arrancarla](#6-cómo-arrancarla)
7. [Usuario demo y tus usuarios](#7-usuario-demo-y-tus-usuarios)
8. [Actualizar una instalación](#8-actualizar-una-instalación)
9. [Solución de problemas](#9-solución-de-problemas)
10. [Estructura del proyecto y más documentación](#10-estructura-del-proyecto-y-más-documentación)

---

## 1. Qué necesitas

### Hardware

| | Recomendado | Sin eso |
|---|---|---|
| **Tarjeta gráfica** | **NVIDIA** con driver **570 o superior** (necesario para CUDA 12.8). Probada con una **RTX 5060 Ti 16 GB** (serie 50). Una canción de 4 minutos se separa en unos **25 segundos**. | Funciona igual con el **procesador**, pero separar es mucho más lento: varios minutos por canción. Los acordes tardan unos segundos más. |
| **Memoria RAM** | 16 GB | Con 8 GB funciona, pero el mezclador carga todas las pistas en la memoria del navegador (unos 550 MB por canción separada). |
| **Disco** | Unos **12 GB libres** para la instalación (los dos entornos con torch para GPU ocupan unos 4,5 GB cada uno) más el espacio de tus canciones | Sin GPU, la instalación ocupa unos 3 GB. |

### Programas

Instálalos **antes** de ejecutar `instalar.bat`. Después de instalarlos, **cierra y vuelve a abrir** la terminal para que se lea el PATH nuevo.

| Programa | Para qué | Descarga oficial |
|---|---|---|
| **Laravel Herd** (gratis) | Sirve la web e incluye **PHP 8.3** y **Composer**. Si prefieres no usar Herd, necesitas PHP 8.3 o superior, Composer y un servidor web. | https://herd.laravel.com/windows (sin Herd: https://windows.php.net/download/ y https://getcomposer.org/download/) |
| **Node.js 22 o superior** (LTS) | Compilar la interfaz | https://nodejs.org/es/download |
| **MySQL 8** (Community Server) | Base de datos. En el instalador elige «Server only» y apunta la contraseña de `root`. | https://dev.mysql.com/downloads/installer/ |
| **Python 3.12** (justo esta versión, no 3.13 ni 3.14) | Motores de separación, acordes y YouTube. **Marca «Add python.exe to PATH»** en la primera pantalla del instalador. | https://www.python.org/downloads/windows/ (busca la última 3.12.x, «Windows installer (64-bit)») |
| **FFmpeg** | Leer y convertir audio. Tienen que estar `ffmpeg.exe` y `ffprobe.exe` en el PATH. | https://ffmpeg.org/download.html → «Windows builds by gyan.dev» → `ffmpeg-release-full.7z`. Descomprímelo, por ejemplo en `C:\ffmpeg`, y agrega `C:\ffmpeg\bin` al PATH. También vale `winget install Gyan.FFmpeg` |
| **Git** | Descargar el proyecto y actualizarlo | https://git-scm.com/download/win |
| Driver de NVIDIA (opcional) | Usar la GPU | https://www.nvidia.com/es-la/drivers/ |

> **¿Cómo agrego una carpeta al PATH?** Menú Inicio → escribe «variables de entorno» → *Editar las variables de entorno del sistema* → **Variables de entorno…** → en *Variables de usuario*, selecciona **Path** → **Editar** → **Nuevo** → pega la carpeta → Aceptar.

---

## 2. Instalación rápida

1. **Descarga el proyecto.** Abre una terminal (PowerShell) y escribe:
   ```powershell
   cd $HOME\Herd
   git clone https://github.com/Logicainformatica18/ACR_audio.git acr_audio
   cd acr_audio
   ```
   `$HOME\Herd` es la carpeta de sitios de Herd: lo que pongas ahí se abre solo en `http://<nombre-de-la-carpeta>.test`. Puedes clonarlo en otra carpeta y luego enlazarla con `herd link acr_audio` (ver [Cómo arrancarla](#6-cómo-arrancarla)).

2. **Ejecuta el instalador:** doble clic en **`instalar.bat`**, o desde la terminal:
   ```powershell
   .\instalar.bat
   ```
   Si tu MySQL tiene contraseña, pásala desde el principio (solo se usa al crear el `.env`):
   ```powershell
   .\instalar.bat -UsuarioBD root -ClaveBD "tu_contraseña"
   ```

El instalador hace todo esto, en orden:

1. **Comprueba los requisitos** (PHP 8.3+, Composer, Node 22+, Python 3.12, FFmpeg y Git) y la GPU NVIDIA. Si falta algo, te dice qué y dónde descargarlo, y se detiene.
2. Crea el **`.env`** a partir de `.env.example` y genera la **APP_KEY**.
3. Comprueba que **MySQL 8** responde con el usuario y la contraseña del `.env`.
4. Ejecuta `composer install`, `npm install` y `npm run build`.
5. Crea los **tres entornos de Python**, cada uno en su carpeta:
   - `tools\separador`: torch y torchaudio (de `https://download.pytorch.org/whl/cu128` si hay GPU NVIDIA, o la versión para procesador si no), luego audio-separator, y descarga el modelo `htdemucs_6s`.
   - `tools\acordes`: torch, librosa, pyrubberband y los modelos BTC; además descarga **rubberband** (cambio de tono) en `tools\afinacion\bin`.
   - `tools\youtube`: yt-dlp y Deno.
6. Crea las tablas (`php artisan migrate`; si la base de datos no existe, la crea) y el **usuario demo**.
7. Muestra un **resumen** de lo instalado y de lo que falta hacer a mano.

La primera vez tarda entre 10 y 30 minutos, según tu conexión: torch para GPU pesa unos 3 GB. **Si un paso falla**, se detiene, explica en español cómo resolverlo, y al volver a ejecutarlo continúa: lo que ya está hecho se salta.

Opciones de `instalar.bat`:

| Opción | Qué hace |
|---|---|
| `-BaseDatos nombre` · `-UsuarioBD usuario` · `-ClaveBD clave` | Datos de MySQL para el `.env` nuevo (por defecto `audio`, `root` y sin contraseña) |
| `-Cpu` | Instala torch para procesador aunque haya GPU NVIDIA |
| `-Solo separador` (o `acordes`, `youtube`) | Instala o repara solo ese motor. Es lo mismo que `tools\separador\instalar.bat` |
| `-SinPausa` | No espera una tecla al terminar |

> Si Windows dice que **no se pueden ejecutar scripts**, usa `instalar.bat`, no `instalar.ps1` directamente: el `.bat` abre PowerShell con permiso solo para este script, sin cambiar la configuración de tu PC. Lo equivalente a mano es `powershell -ExecutionPolicy Bypass -File instalar.ps1`.

Cuando termine, sigue con [Ajustes de Herd](#5-ajustes-de-herd-para-subir-archivos-grandes) (si el resumen lo pide) y [Cómo arrancarla](#6-cómo-arrancarla).

---

## 3. Instalación manual, paso a paso

Es lo mismo que hace `instalar.bat`, por si prefieres hacerlo tú o algo falla. Ejecuta todo en PowerShell, dentro de la carpeta del proyecto.

```powershell
# 1) Dependencias de PHP (crea la carpeta vendor, que necesita artisan)
composer install

# 2) Configuración
copy .env.example .env
notepad .env                # revisa DB_DATABASE, DB_USERNAME, DB_PASSWORD y APP_URL
php artisan key:generate

#    Dependencias de JavaScript y compilar la interfaz
npm install
npm run build

# 3) Motor de separación (tools\separador)
py -3.12 -m venv tools\separador\.venv
tools\separador\.venv\Scripts\python.exe -m pip install --upgrade pip
#    a) CON GPU NVIDIA: torch con CUDA 12.8 PRIMERO, luego el resto
#       (requirements.txt incluye constraints.txt, que impide que se cambie torch)
tools\separador\.venv\Scripts\python.exe -m pip install torch==2.11.0 torchaudio==2.11.0 torchvision==0.26.0 --index-url https://download.pytorch.org/whl/cu128
tools\separador\.venv\Scripts\python.exe -m pip install -r tools\separador\requirements.txt
#    b) SIN GPU (en lugar de a):
#    tools\separador\.venv\Scripts\python.exe -m pip install torch==2.11.0 torchaudio==2.11.0 torchvision==0.26.0 --index-url https://download.pytorch.org/whl/cpu
#    tools\separador\.venv\Scripts\python.exe -m pip install -r tools\separador\requirements-cpu.txt
#    Modelo (opcional: si no, se descarga solo la primera vez que separas)
tools\separador\.venv\Scripts\audio-separator.exe --download_model_only -m htdemucs_6s.yaml --model_file_dir tools\separador\modelos

# 4) Motor de acordes (tools\acordes)
py -3.12 -m venv tools\acordes\.venv
tools\acordes\.venv\Scripts\python.exe -m pip install torch==2.11.0 --index-url https://download.pytorch.org/whl/cu128
#    (sin GPU: --index-url https://download.pytorch.org/whl/cpu)
tools\acordes\.venv\Scripts\python.exe -m pip install -r tools\acordes\requirements.txt
tools\acordes\.venv\Scripts\python.exe tools\acordes\descargar_modelos.py
#    Cambio de tono: descarga rubberband-4.0.0-gpl-executable-windows.zip de
#    https://breakfastquay.com/rubberband/ y copia su contenido en tools\afinacion\bin
#    (macOS: brew install rubberband · Linux: apt install rubberband-cli; ver tools\afinacion\README.md)

# 5) Motor de YouTube (tools\youtube)
py -3.12 -m venv tools\youtube\.venv
tools\youtube\.venv\Scripts\python.exe -m pip install -r tools\youtube\requirements.txt

# 6) Base de datos y usuario demo
php artisan migrate         # si la base de datos no existe, la crea
php artisan db:seed         # usuario demo (solo con APP_ENV=local)
```

Si no tienes el comando `py`, usa la ruta de tu Python 3.12, por ejemplo `C:\Users\<tú>\AppData\Local\Programs\Python\Python312\python.exe -m venv ...`.

**¿Dónde quedan los modelos?**

| Motor | Carpeta | Tamaño |
|---|---|---|
| Separación | `tools\separador\modelos\` (`htdemucs_6s.yaml` y su archivo `.th`). Si eliges otro modelo en Preferencias, se descarga ahí la primera vez que lo uses. | unos 60 MB por modelo |
| Guitarra solista / rítmica | `tools\separador\modelos\` (`becruily_guitar.ckpt`, `model_mel_band_roformer_ep_72_sdr_3.2232.ckpt` y sus `.yaml`). Se descargan solos de Hugging Face la primera vez que divides una guitarra, y se comprueba su SHA-256. | 45 MB + 337 MB |
| Acordes | `tools\acordes\modelos\` (`btc_model_large_voca.pt` y `btc_model.pt`) | 12 MB cada uno |
| YouTube | No usa modelos | — |

Ninguna de estas carpetas se sube a git.

---

## 4. Configuración del .env

El archivo `.env` (en la carpeta del proyecto) guarda tu configuración. Ábrelo con el Bloc de notas. **Nunca lo compartas ni lo subas a git**: contiene tu clave de la aplicación y la contraseña de MySQL. Las rutas de Windows van entre **comillas simples**, por ejemplo `'D:\audios'`.

### Generales

| Variable | Qué es | Valor habitual |
|---|---|---|
| `APP_URL` | Dirección de la web. Con Herd es `http://<nombre-de-la-carpeta>.test` | `http://acr_audio.test` |
| `APP_ENV` | `local` en tu PC. Con `production` no se crea el usuario demo | `local` |
| `APP_KEY` | Clave de cifrado. La genera el instalador (`php artisan key:generate`); no la cambies después o se cerrarán las sesiones | — |
| `DB_HOST`, `DB_PORT` | Dónde está MySQL | `127.0.0.1`, `3306` |
| `DB_DATABASE` | Nombre de la base de datos (se crea sola si no existe) | `audio` |
| `DB_USERNAME`, `DB_PASSWORD` | Usuario y contraseña de MySQL | `root` y la que pusiste al instalar MySQL |
| `QUEUE_CONNECTION` | La cola de trabajos va en la base de datos; no lo cambies | `database` |

### Audios

| Variable | Qué es | Por defecto |
|---|---|---|
| `AUDIO_STORAGE_PATH` | Carpeta donde se guardan tus canciones, sus pistas y las mezclas exportadas. Puede ser absoluta (`'D:\audios'`) o relativa al proyecto | Vacía = `storage\app\private\audio` |
| `AUDIO_MAX_UPLOAD_MB` | Tamaño máximo por archivo subido, en MB. Tiene que ser menor que los límites de PHP y nginx (ver [Ajustes de Herd](#5-ajustes-de-herd-para-subir-archivos-grandes)) | `250` |

### Motor de separación

| Variable | Qué es | Por defecto |
|---|---|---|
| `SEPARATOR_BIN` | Ruta de `audio-separator.exe` | Vacía = `tools\separador\.venv\Scripts\audio-separator.exe` |
| `SEPARATOR_MODELS_DIR` | Carpeta de los modelos | Vacía = `tools\separador\modelos` |
| `SEPARATOR_AUTO_DOWNLOAD` | Descargar un modelo la primera vez que se usa. `true` o `false` | Vacía = sí, si la carpeta de modelos está dentro del proyecto. **Nunca escribe en una carpeta externa** |
| `SEPARATOR_MODEL` | Modelo por defecto (cada usuario puede elegir otro en Preferencias) | `htdemucs_6s.yaml` (6 pistas) |
| `SEPARATOR_OUTPUT_FORMAT` | Formato final de las pistas separadas: `FLAC` (16 bits; el trabajo interno va en WAV) o `WAV`. Los originales no se convierten | `FLAC` |
| `SEPARATOR_TIMEOUT` / `SEPARATOR_STALL_TIMEOUT` | Segundos máximos por canción / sin ninguna salida nueva para darla por colgada | `3600` / `180` |
| `GPU_RETRY_WAIT` | Si la separación o la guitarra se quedan sin memoria, segundos de espera antes del único reintento | `5` |

Si ya tienes **audio-separator instalado en otra carpeta**, puedes usarlo en lugar del del proyecto:
```ini
SEPARATOR_BIN='D:\separador\.venv\Scripts\audio-separator.exe'
SEPARATOR_MODELS_DIR='D:\separador\modelos'
```
En ese caso, `instalar.bat` no instala `tools\separador`.

### Guitarra solista / rítmica

| Variable | Qué es | Por defecto |
|---|---|---|
| `GUITARS_PYTHON` | Python con el que se ejecuta `tools\separador\guitarras.py` | Vacía = el `python.exe` junto a `SEPARATOR_BIN` (el mismo entorno del separador) |
| `GUITARS_MODELS_DIR` | Carpeta de los modelos de becruily y listra92 | Vacía = `tools\separador\modelos` |
| `GUITARS_AUTO_DOWNLOAD` | Descargarlos la primera vez. `true` o `false` | Vacía = sí, si la carpeta está dentro del proyecto |
| `GUITARS_OVERLAP` | Ventanas solapadas por trozo: `4` = mejor calidad; `2` = la mitad de tiempo | `4` |
| `GUITARS_TIMEOUT` / `GUITARS_STALL_TIMEOUT` | Segundos máximos / sin salida nueva para darlo por colgado | `1800` / `300` |

### Motor de acordes y de YouTube

| Variable | Qué es | Por defecto |
|---|---|---|
| `CHORDS_PYTHON`, `CHORDS_SCRIPT`, `CHORDS_MODELS_DIR` | Python, script y modelos del motor de acordes | Vacías = los de `tools\acordes` |
| `CHORDS_MODEL` | `btc-large` (reconoce 7, maj7, m7, dim, sus…) o `btc-majmin` (solo mayor y menor) | `btc-large` |
| `CHORDS_TIMEOUT` / `CHORDS_STALL_TIMEOUT` | Segundos máximos por canción / sin salida nueva | `900` / `300` |
| `PITCH_PYTHON`, `PITCH_SCRIPT`, `RUBBERBAND_BIN` | Python y script del cambio de tono, y el programa rubberband | Vacías = el Python de acordes, `tools\afinacion\afinacion.py` y `tools\afinacion\bin\rubberband.exe` |
| `PITCH_TIMEOUT` / `PITCH_STALL_TIMEOUT` / `PITCH_CACHE_VERSIONS` | Segundos máximos / sin avance, y versiones transpuestas guardadas por canción | `1800` / `180` / `3` |
| `YOUTUBE_PYTHON`, `YOUTUBE_SCRIPT` | Python y script del motor de YouTube | Vacías = los de `tools\youtube` |
| `YOUTUBE_TIMEOUT` / `YOUTUBE_STALL_TIMEOUT` | Segundos máximos por descarga / sin avance | `1800` / `180` |
| `YOUTUBE_DELAY` / `YOUTUBE_MAX_BATCH` | Segundos de espera entre descargas / videos máximos por importación | `8` / `1000` |
| `YOUTUBE_VIDEO` / `YOUTUBE_VIDEO_QUALITY` | Descargar el video (sin audio) para verlo en el mezclador / alto máximo en px | `on` / `720` |

Después de cambiar el `.env`, **cierra y vuelve a abrir `iniciar.bat`** para que los trabajadores lean los valores nuevos.

---

## 5. Ajustes de Herd para subir archivos grandes

Por defecto PHP solo acepta archivos de 2 MB. Para subir canciones de hasta 250 MB hay que cambiar **dos archivos**. El resumen del instalador te avisa si hace falta.

**1) PHP** — `C:\Users\<tu usuario>\.config\herd\bin\php83\php.ini`

Para ver qué archivo usa tu PHP: `php --ini` (línea *Loaded Configuration File*). Busca estas líneas y déjalas así:
```ini
upload_max_filesize = 256M
post_max_size = 260M
```
También puedes cambiarlo desde la ventana de Herd: **PHP → (tu versión) → Max file upload size**.

**2) nginx (el servidor web de Herd)** — `C:\Users\<tu usuario>\.config\herd\config\nginx\herd.conf`

Dentro del bloque `server { ... }` tiene que estar:
```nginx
client_max_body_size 260M;
```
Sin esto, los archivos de más de 128 MB fallan con *413 Request Entity Too Large*. Si cambias el tamaño de subida desde la ventana de Herd, Herd puede reescribir este archivo: comprueba que siga en 260M o más.

**3) Reinicia Herd**: en una terminal, `herd restart`, o en la ventana de Herd **Stop all** y luego **Start all**.

> Las mezclas exportadas también se suben al servidor para convertirlas a MP3 o FLAC, con el mismo límite: unos 21 minutos por exportación con 250 MB.

---

## 6. Cómo arrancarla

1. **Herd** abierto (icono en la bandeja del sistema, junto al reloj). Herd se encarga de PHP y nginx.
2. **MySQL** encendido. Si lo instalaste como servicio de Windows (`MySQL80`), arranca solo con el PC. Si no: `services.msc` → *MySQL80* → Iniciar.
3. **Que Herd conozca la carpeta.** Si clonaste el proyecto dentro de `C:\Users\<tú>\Herd`, ya está. Si no, en la carpeta del proyecto ejecuta una vez:
   ```powershell
   herd link acr_audio
   ```
   Así se abrirá en `http://acr_audio.test`. Si usas otro nombre, pon el mismo en `APP_URL` del `.env`.
4. Doble clic en **`iniciar.bat`**. Se abren **tres ventanas negras**: los trabajadores que procesan las tareas largas. **Déjalas abiertas** mientras uses ACR Audio:

   | Ventana | Qué hace |
   |---|---|
   | **1 SEPARACION de pistas** | Separa las canciones de una en una (cola `separation`, usa la GPU) |
   | **2 ACORDES** | Detecta los acordes en paralelo a la separación (cola `acordes`) |
   | **3 DESCARGAS de YouTube** | Descarga los videos de uno en uno, en FLAC (cola `descargas`) |

   Si cierras alguna, lo pendiente se queda «En cola» sin perderse y se procesa cuando vuelvas a abrir `iniciar.bat`. Si un trabajador se cae, se reinicia solo a los 5 segundos.
5. Abre **http://acr_audio.test** e inicia sesión.

La [guía de uso](docs/USO.md) explica cada función: subir, YouTube, carpetas, mezclador, acordes y exportar.

---

## 7. Usuario demo y tus usuarios

El instalador crea un **usuario demo** para probar la aplicación:

| Correo | Contraseña |
|---|---|
| `demo@acr.test` | `demo12345` |

- Solo se crea con `APP_ENV=local` (nunca en producción). Si lo vuelves a ejecutar, no cambia su contraseña.
- **Cámbiale la contraseña** en *(tu nombre, abajo a la izquierda) → Configuración → Contraseña*, o mejor **crea tu propio usuario** (el registro público está desactivado):
  ```powershell
  php artisan usuario:crear
  ```
  Te pide el nombre, el correo y la contraseña (mínimo 12 caracteres, con letras y números). Con `--generar` crea una contraseña segura y la muestra una sola vez.

---

## 8. Actualizar una instalación

En la carpeta del proyecto:

```powershell
git pull
composer install
npm install
npm run build
php artisan migrate
```

Después **cierra las tres ventanas de `iniciar.bat` y vuelve a abrirlo**: cada trabajador carga el código al arrancar. Si la actualización cambió algún `requirements.txt` de `tools\`, ejecuta también `.\instalar.bat` (salta lo que ya está y actualiza lo demás).

Para actualizar solo yt-dlp, porque YouTube cambia a menudo: *Configuración → Preferencias → Actualizar yt-dlp*, o `php artisan youtube:actualizar`.

---

## 9. Solución de problemas

**La separación no usa la GPU (va muy lenta).**
Comprueba qué ve torch:
```powershell
tools\separador\.venv\Scripts\python.exe -c "import torch; print(torch.__version__, torch.cuda.is_available())"
```
- Si sale `+cpu` o `False`: actualiza el **driver de NVIDIA a 570 o superior** (`nvidia-smi` muestra la versión) y reinstala el motor con `.\instalar.bat -Solo separador`.
- Si sale otra versión sin `+cu128` (por ejemplo `2.15.0`), algún `pip install` hecho a mano la cambió. Borra `tools\separador\.venv` y ejecuta `.\instalar.bat -Solo separador`. El instalador ya fija estas versiones con `tools\separador\constraints.txt`.
- Si sale `2.11.0+cu128 True`, todo está bien: la GPU se usa. En la ventana *1 SEPARACION* el log muestra `CUDA is available`.

**Aviso de onnxruntime en el log: `Failed to load cublas64_13.dll` u «onnxruntime-gpu is built with CUDA 13.x».**
No afecta. Viene de onnxruntime-gpu, que solo se usa con modelos ONNX (MDX). `htdemucs_6s` usa PyTorch con CUDA 12.8, que sí funciona. Puedes ignorarlo.

**La página sale en blanco** (o sin estilos).
Seguramente existe el archivo `public\hot`, que deja un `npm run dev` cerrado a medias: la web intenta cargar el código desde un servidor que ya no existe. Bórralo y recompila:
```powershell
del public\hot
npm run build
```

**El login se queda cargando al pulsar «Entrar».**
- Si existe `public\hot`, bórralo (ver el punto anterior).
- **MySQL** tiene que estar encendido (`services.msc` → *MySQL80*). Los datos `DB_*` del `.env` tienen que ser correctos.
- Mira el final de `storage\logs\laravel.log`.

**Las subidas grandes fallan.**
- *413 Request Entity Too Large* → el límite de **nginx** (`client_max_body_size`).
- «El archivo es demasiado grande» o un error sin mensaje → el límite de **PHP** (`upload_max_filesize` y `post_max_size`).

Ver [Ajustes de Herd](#5-ajustes-de-herd-para-subir-archivos-grandes), y reinicia Herd después de cambiarlos.

**Una separación se queda trabada** («Separando 39 %» sin avanzar).
- Comprueba que la ventana *1 SEPARACION* de `iniciar.bat` está abierta.
- Si un proceso se cuelga (más de 3 minutos sin salida) o se cierra a mitad, la canción pasa sola a **Error** en menos de un minuto y la cola sigue. Pulsa **Reintentar**.
- También puedes pulsar **Cancelar** en cualquier momento.
- El motivo queda en **Ver log**.

**«No se encuentra audio-separator» o «El modelo … no está descargado».**
Ejecuta `.\instalar.bat -Solo separador`. Si usas un separador externo, revisa `SEPARATOR_BIN` y `SEPARATOR_MODELS_DIR` en el `.env`.

**Las descargas de YouTube fallan con «yt-dlp parece desactualizado».**
YouTube cambia a menudo y yt-dlp publica arreglos casi cada semana. Pulsa *Configuración → Preferencias → Actualizar yt-dlp*, o ejecuta `php artisan youtube:actualizar`.

**Las canciones se quedan «En cola» para siempre.**
Falta abrir `iniciar.bat` (o se cerró su ventana). Al abrirlo, se procesan.

**Cambié código o el `.env` y no se nota.**
Cierra las tres ventanas de `iniciar.bat` y vuelve a abrirlo. Si cambiaste archivos de `resources\js`, ejecuta `npm run build`.

---

## 10. Estructura del proyecto y más documentación

```
app/                 Backend Laravel: modelos, controladores, trabajos de la cola, servicios
  Jobs/              SeparateSong (separar), AnalyzeChords (acordes), DownloadYoutube
  Services/          Separator, ChordEngine, YoutubeEngine, QueueWatchdog (cuelgues)
database/            Migraciones y el seeder del usuario demo
resources/js/        Interfaz en React + TypeScript (páginas, mezclador, componentes)
tools/
  separador/         Motor de separación: requirements.txt (+ .venv y modelos, fuera de git)
  acordes/           Motor de acordes BTC en Python (+ .venv y modelos, fuera de git)
  youtube/           Motor de YouTube: yt-dlp + Deno (+ .venv, fuera de git)
tests/               Tests automáticos (php artisan test y npm run test:js)
docs/                Documentación
instalar.bat         Instalación (abre instalar.ps1)
iniciar.bat          Arranca los 3 trabajadores de la cola
```

**Tecnología:** Laravel 12 (PHP 8.3), MySQL 8, React + Inertia + TypeScript + Tailwind, [audio-separator](https://github.com/nomadkaraoke/python-audio-separator) (`htdemucs_6s`), [BTC](https://github.com/jayg996/BTC-ISMIR19) para acordes y [yt-dlp](https://github.com/yt-dlp/yt-dlp).

**Comandos útiles**

| Comando | Qué hace |
|---|---|
| `php artisan usuario:crear` | Crear un usuario |
| `php artisan test` · `npm run test:js` | Tests automáticos. Usan una base temporal en memoria: no tocan tus datos |
| `tools\separador\.venv\Scripts\python.exe -m unittest discover -s tools\separador\tests` | Tests del motor: los modelos de guitarra cargan completos (ejecútalo tras actualizar audio-separator) y la medición de volumen contra EBU Tech 3341 |
| `tools\acordes\.venv\Scripts\python.exe -m unittest discover -s tools\afinacion\tests` | Tests del cambio de tono: detección con tonos de 440 y 446 Hz, La +3 semitonos = Do (523,25 Hz) y pistas con la misma cantidad de muestras |
| `php artisan acordes:analizar` | Encolar los acordes de las canciones que no los tienen (`--todas`: todas) |
| `php artisan ondas:calcular` | Precalcular las formas de onda que falten |
| `php artisan youtube:actualizar` | Actualizar yt-dlp y Deno |

**Documentación**

- [docs/USO.md](docs/USO.md): guía de uso, función por función.
- [docs/ARQUITECTURA.md](docs/ARQUITECTURA.md): tablas, colas, almacenamiento y cómo se sirven los audios.
- [docs/DECISIONES.md](docs/DECISIONES.md): qué se decidió y por qué.
- [docs/PROGRESO.md](docs/PROGRESO.md): qué está hecho y problemas conocidos.
