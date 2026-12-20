<#
  ACR Audio - instalación en Windows desde una copia recién clonada.

  Lo más fácil: doble clic en instalar.bat (abre este script).
  Desde una terminal, en la carpeta del proyecto:
      powershell -ExecutionPolicy Bypass -File instalar.ps1
  Opciones:
      -BaseDatos audio -UsuarioBD root -ClaveBD secreto   (solo al crear el .env)
      -Cpu        instala torch para procesador aunque haya GPU NVIDIA
      -Solo separador|acordes|youtube   (re)instala solo ese motor
      -SinPausa   no espera una tecla al terminar

  Se puede ejecutar otra vez sin problema: lo que ya está hecho se salta o se
  comprueba rápido. Si un paso falla, se detiene y explica cómo resolverlo.
#>
param(
    [string]$BaseDatos,
    [string]$UsuarioBD,
    [string]$ClaveBD,
    [switch]$Cpu,
    [ValidateSet('todo', 'separador', 'acordes', 'youtube')]
    [string]$Solo = 'todo',
    [switch]$SinPausa
)

$ErrorActionPreference = 'Continue'
Set-Location -LiteralPath $PSScriptRoot
try { [Console]::OutputEncoding = [Text.Encoding]::UTF8 } catch {}
$Raiz = $PSScriptRoot
$TorchVersion = '2.11.0'
$TorchVisionVersion = '0.26.0'  # la que corresponde a torch 2.11 (tools\separador\constraints.txt)
$Resumen = New-Object System.Collections.Generic.List[string]
$AMano = New-Object System.Collections.Generic.List[string]

function Titulo($t) { Write-Host ''; Write-Host "=== $t ===" -ForegroundColor Cyan }
function Ok($t) { Write-Host "  [OK] $t" -ForegroundColor Green }
function Aviso($t) { Write-Host "  [AVISO] $t" -ForegroundColor Yellow }
function Pausar { if (-not $SinPausa) { Write-Host ''; Read-Host 'Pulsa Enter para cerrar' | Out-Null } }

function Detener($paso, $como) {
    Write-Host ''
    Write-Host "  [ERROR] Falló: $paso" -ForegroundColor Red
    Write-Host "  Cómo resolverlo: $como" -ForegroundColor Yellow
    Write-Host '  Cuando lo arregles, vuelve a ejecutar instalar.bat: continúa donde se quedó.'
    Pausar
    exit 1
}

# Ejecuta un comando externo y se detiene si termina con error.
function Paso($desc, [scriptblock]$cmd, $como) {
    Write-Host "  -> $desc"
    $global:LASTEXITCODE = 0
    & $cmd
    if ($LASTEXITCODE -ne 0) { Detener $desc $como }
}

function Existe($exe) { return [bool](Get-Command $exe -ErrorAction SilentlyContinue) }

function LeerEnv($clave) {
    if (-not (Test-Path .env)) { return '' }
    foreach ($l in [IO.File]::ReadAllLines("$Raiz\.env")) {
        if ($l -match "^\s*$clave\s*=\s*(.*)$") { return $Matches[1].Trim().Trim("'").Trim('"') }
    }
    return ''
}

function GuardarUtf8($ruta, $texto) {
    # Sin BOM: con BOM, Laravel no leería la primera línea del .env.
    [IO.File]::WriteAllText($ruta, $texto, (New-Object Text.UTF8Encoding $false))
}

Write-Host '==================================================================' -ForegroundColor Cyan
Write-Host '  ACR Audio - instalación' -ForegroundColor Cyan
Write-Host "  Carpeta: $Raiz" -ForegroundColor Cyan
Write-Host '==================================================================' -ForegroundColor Cyan

# ---------------------------------------------------------------- requisitos
Titulo '1. Requisitos'
$faltan = New-Object System.Collections.Generic.List[string]
$todo = $Solo -eq 'todo'

if ($todo) {
    if (Existe php) {
        $phpV = (php -r 'echo PHP_VERSION;') 2>$null
        if ([version]($phpV -replace '[^0-9.].*$', '') -ge [version]'8.3') {
            $mods = php -m 2>$null
            $sinExt = @('pdo_mysql', 'mbstring', 'fileinfo', 'openssl', 'curl', 'zip') | Where-Object { $mods -notcontains $_ }
            if ($sinExt) { $faltan.Add("PHP no tiene activadas estas extensiones: $($sinExt -join ', '). Actívalas en php.ini (Herd las trae activadas).") }
            else { Ok "PHP $phpV" }
        } else { $faltan.Add("PHP 8.3 o superior (tienes $phpV). Laravel Herd: https://herd.laravel.com/windows") }
    } else { $faltan.Add('PHP 8.3 o superior. Lo más fácil: Laravel Herd (trae PHP y Composer): https://herd.laravel.com/windows') }

    if (Existe composer) { Ok ('Composer ' + ((composer --version 2>$null) -split ' ')[2]) }
    else { $faltan.Add('Composer (viene con Herd; si no usas Herd: https://getcomposer.org/download/)') }

    if (Existe node) {
        $nodeV = (node -v) -replace '^v', ''
        if ([int]($nodeV.Split('.')[0]) -ge 22) { Ok "Node.js $nodeV" }
        else { $faltan.Add("Node.js 22 o superior (tienes $nodeV): https://nodejs.org/es/download") }
    } else { $faltan.Add('Node.js 22 o superior (versión LTS): https://nodejs.org/es/download') }

    if (Existe git) { Ok ((git --version) -replace 'git version ', 'Git ') }
    else { $faltan.Add('Git: https://git-scm.com/download/win') }
}

# Python 3.12: primero el lanzador "py", si no "python".
$PyExe = $null
if (Existe py) { $p = (py -3.12 -c 'import sys; print(sys.executable)') 2>$null; if ($LASTEXITCODE -eq 0 -and $p) { $PyExe = $p.Trim() } }
if (-not $PyExe -and (Existe python)) {
    $v = (python -c 'import sys; print(''%d.%d'' % sys.version_info[:2])') 2>$null
    if ($v -eq '3.12') { $PyExe = ((python -c 'import sys; print(sys.executable)') 2>$null).Trim() }
}
if ($PyExe) { Ok "Python 3.12 ($PyExe)" }
else { $faltan.Add('Python 3.12 (no 3.13 ni 3.14: torch y audio-separator se probaron con 3.12). Al instalarlo marca "Add python.exe to PATH": https://www.python.org/downloads/windows/') }

if ((Existe ffmpeg) -and (Existe ffprobe)) { Ok (((ffmpeg -version 2>$null) | Select-Object -First 1) -replace ' Copyright.*$', '') }
else { $faltan.Add('FFmpeg (ffmpeg.exe y ffprobe.exe en el PATH). Descarga "release full" de https://www.gyan.dev/ffmpeg/builds/ (enlazado desde https://ffmpeg.org/download.html), descomprime y agrega su carpeta bin al PATH. O: winget install Gyan.FFmpeg') }

# GPU NVIDIA (opcional)
$Gpu = $false
if (-not $Cpu -and (Existe nvidia-smi)) {
    $info = (nvidia-smi --query-gpu=name,driver_version --format=csv,noheader) 2>$null | Select-Object -First 1
    if ($LASTEXITCODE -eq 0 -and $info) {
        $Gpu = $true
        $nombreGpu, $driver = $info.Split(',') | ForEach-Object { $_.Trim() }
        if ([int]($driver.Split('.')[0]) -ge 570) { Ok "GPU $nombreGpu (driver $driver)" }
        else {
            Aviso "GPU $nombreGpu con driver ${driver}: CUDA 12.8 necesita el 570 o superior. Se instala igual, pero hasta que actualices el driver se usará el procesador: https://www.nvidia.com/es-la/drivers/"
            $AMano.Add('Actualizar el driver de NVIDIA a la versión 570 o superior.')
        }
    }
}
if (-not $Gpu) {
    if ($Cpu) { Aviso 'Opción -Cpu: se instala torch para procesador.' }
    else { Aviso 'No se detectó una GPU NVIDIA (es opcional). Se instala torch para procesador: funciona, pero separar es mucho más lento.' }
}

if ($faltan.Count) {
    Write-Host ''
    Write-Host '  Falta instalar:' -ForegroundColor Red
    foreach ($f in $faltan) { Write-Host "   - $f" -ForegroundColor Red }
    Detener 'comprobación de requisitos' 'instala lo que falta (enlaces de arriba), cierra esta ventana y vuelve a abrir instalar.bat para que se lea el PATH nuevo.'
}

# ---------------------------------------------------------------- .env y MySQL
if ($todo) {
    Titulo '2. Configuración (.env)'
    if (-not (Test-Path .env)) {
        $env_ = [IO.File]::ReadAllText("$Raiz\.env.example")
        $sitio = (Split-Path -Leaf $Raiz).ToLower()
        $env_ = $env_ -replace '(?m)^APP_URL=[^\r\n]*', "APP_URL=http://$sitio.test"
        if ($BaseDatos) { $env_ = $env_ -replace '(?m)^DB_DATABASE=[^\r\n]*', "DB_DATABASE=$BaseDatos" }
        if ($UsuarioBD) { $env_ = $env_ -replace '(?m)^DB_USERNAME=[^\r\n]*', "DB_USERNAME=$UsuarioBD" }
        if ($ClaveBD) { $env_ = $env_ -replace '(?m)^DB_PASSWORD=[^\r\n]*', "DB_PASSWORD='$ClaveBD'" }
        GuardarUtf8 "$Raiz\.env" $env_
        Ok ".env creado a partir de .env.example (APP_URL=http://$sitio.test)"
        $Resumen.Add('.env creado')
    } else {
        Ok '.env ya existe: no se modifica'
        if ($BaseDatos -or $UsuarioBD -or $ClaveBD) { Aviso 'Las opciones de base de datos solo se aplican al crear el .env. Edita el .env a mano.' }
    }
    if (-not (LeerEnv 'APP_KEY')) {
        # Igual que "php artisan key:generate" (base64 de 32 bytes al azar), pero sin
        # necesitar vendor\, que todavía no existe en una copia recién clonada.
        $bytes = New-Object byte[] 32
        [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
        $clave = 'base64:' + [Convert]::ToBase64String($bytes)
        $texto = [IO.File]::ReadAllText("$Raiz\.env") -replace '(?m)^APP_KEY=[^\r\n]*', "APP_KEY=$clave"
        GuardarUtf8 "$Raiz\.env" $texto
        if (LeerEnv 'APP_KEY') { Ok 'APP_KEY generada' } else { Detener 'generar APP_KEY' 'el .env no tiene la línea APP_KEY=. Cópialo otra vez desde .env.example.' }
    } else { Ok 'APP_KEY ya generada' }

    Titulo '3. MySQL'
    $env:ACR_DB_HOST = LeerEnv 'DB_HOST'; $env:ACR_DB_PORT = LeerEnv 'DB_PORT'
    $env:ACR_DB_USER = LeerEnv 'DB_USERNAME'; $env:ACR_DB_PASS = LeerEnv 'DB_PASSWORD'
    $prueba = Join-Path $env:TEMP 'acr_mysql_check.php'
    GuardarUtf8 $prueba @'
<?php
try {
    $pdo = new PDO('mysql:host='.getenv('ACR_DB_HOST').';port='.getenv('ACR_DB_PORT'), getenv('ACR_DB_USER'), getenv('ACR_DB_PASS') ?: '', [PDO::ATTR_TIMEOUT => 5]);
    echo 'OK '.$pdo->query('select version()')->fetchColumn();
} catch (Throwable $e) {
    echo 'ERR '.$e->getMessage();
}
'@
    $r = (php $prueba) 2>$null
    Remove-Item $prueba -ErrorAction SilentlyContinue
    if ($r -like 'OK *') {
        $mysqlV = $r.Substring(3)
        if ([int]($mysqlV.Split('.')[0]) -ge 8) { Ok "MySQL $mysqlV en $($env:ACR_DB_HOST):$($env:ACR_DB_PORT), base de datos «$(LeerEnv 'DB_DATABASE')»" }
        else { Detener "MySQL $mysqlV" 'ACR Audio necesita MySQL 8 o superior: https://dev.mysql.com/downloads/installer/' }
    } elseif ($r -match 'Access denied') {
        Detener 'conexión a MySQL (usuario o contraseña incorrectos)' 'pon el usuario y la contraseña de MySQL en DB_USERNAME y DB_PASSWORD del .env (si la contraseña tiene símbolos, entre comillas simples).'
    } else {
        Detener "conexión a MySQL ($r)" 'MySQL no responde. Enciéndelo (servicio "MySQL80" en services.msc, o desde Herd Pro) o instálalo: https://dev.mysql.com/downloads/installer/ . Revisa DB_HOST y DB_PORT en el .env.'
    }

    # ---------------------------------------------------------------- PHP y JavaScript
    Titulo '4. Dependencias de PHP y JavaScript'
    Paso 'composer install' { composer install --no-interaction --prefer-dist } 'revisa tu conexión a internet; si menciona una extensión de PHP, actívala en php.ini.'
    Paso 'npm install' { npm install --no-fund --no-audit } 'revisa tu conexión a internet. Si sigue fallando, borra la carpeta node_modules y vuelve a intentarlo.'
    if (Test-Path public\hot) { Remove-Item public\hot; Aviso 'Se borró public\hot (de un "npm run dev" anterior): la web usará la versión compilada.' }
    Paso 'npm run build' { npm run build } 'lee el error de arriba; normalmente se arregla borrando node_modules y repitiendo instalar.bat.'
    $Resumen.Add('Dependencias de PHP y JavaScript, frontend compilado')
}

# ---------------------------------------------------------------- motores de Python
# Crea (si falta) el .venv de un motor y devuelve su python.exe. La salida de los
# comandos va a la pantalla (Out-Host) para que no se mezcle con el valor devuelto.
function NuevoVenv($motor) {
    $py = "$Raiz\tools\$motor\.venv\Scripts\python.exe"
    if (-not (Test-Path $py)) {
        Paso "Creando el entorno de Python de tools\$motor" { & $PyExe -m venv "$Raiz\tools\$motor\.venv" } 'revisa que Python 3.12 esté bien instalado (vuelve a ejecutar su instalador y elige "Repair").' | Out-Host
    }
    & $py -m pip install --upgrade pip --quiet --disable-pip-version-check | Out-Host
    return $py
}

function InstalarTorch($py, $conAudio) {
    $idx = if ($Gpu) { 'https://download.pytorch.org/whl/cu128' } else { 'https://download.pytorch.org/whl/cpu' }
    $paquetes = @("torch==$TorchVersion")
    # torchvision también desde aquí: si no, una dependencia lo trae de PyPI y
    # arrastra otra versión de torch sin CUDA.
    if ($conAudio) { $paquetes += "torchaudio==$TorchVersion", "torchvision==$TorchVisionVersion" }
    $tipo = if ($Gpu) { 'CUDA 12.8, unos 3 GB' } else { 'procesador, unos 300 MB' }
    Paso "Instalando $($paquetes -join ' y ') ($tipo)" { & $py -m pip install @paquetes --index-url $idx --disable-pip-version-check } 'revisa tu conexión y el espacio libre en disco (hacen falta unos 10 GB en total) y vuelve a ejecutar instalar.bat.'
}

function EstadoTorch($py, $motor) {
    $r = "$((& $py -c 'import torch; print(torch.__version__, ''GPU'' if torch.cuda.is_available() else ''procesador'')') 2>$null)".Trim()
    if (-not $r) {
        Detener "torch no funciona en tools\$motor" "borra la carpeta tools\$motor\.venv y vuelve a ejecutar instalar.bat."
    }
    if ($Gpu -and $r -notmatch "^$([regex]::Escape($TorchVersion))\+cu128 GPU$") {
        Detener "torch de tools\$motor no usa la GPU ($r)" "borra la carpeta tools\$motor\.venv y vuelve a ejecutar instalar.bat. Si se repite, actualiza el driver de NVIDIA (570 o más nuevo) o usa la opción -Cpu."
    }
    return $r
}

if ($Solo -in 'todo', 'separador') {
    Titulo '5. Motor de separación (tools\separador)'
    $externo = LeerEnv 'SEPARATOR_BIN'
    if ($todo -and $externo -and (Test-Path -LiteralPath $externo)) {
        Ok "El .env usa un separador propio ($externo): no se instala el del proyecto."
        $Resumen.Add("Separador: el del .env ($externo)")
    } else {
        $py = NuevoVenv 'separador'
        InstalarTorch $py $true
        $req = if ($Gpu) { 'requirements.txt' } else { 'requirements-cpu.txt' }
        Paso "Instalando audio-separator ($req)" { & $py -m pip install -r "$Raiz\tools\separador\$req" --disable-pip-version-check } 'revisa tu conexión y vuelve a intentarlo.'
        $modelo = LeerEnv 'SEPARATOR_MODEL'; if (-not $modelo) { $modelo = 'htdemucs_6s.yaml' }
        $dirModelos = "$Raiz\tools\separador\modelos"
        if (-not (Test-Path "$dirModelos\$modelo")) {
            Paso "Descargando el modelo $modelo (unos 60 MB, a tools\separador\modelos)" { & "$Raiz\tools\separador\.venv\Scripts\audio-separator.exe" --download_model_only -m $modelo --model_file_dir $dirModelos } 'revisa tu conexión. Si no se puede ahora, no pasa nada: se descargará sola la primera vez que separes una canción.'
        } else { Ok "Modelo $modelo ya descargado" }
        $t = EstadoTorch $py 'separador'
        Ok "Separación lista: torch $t"
        $Resumen.Add("Separador en tools\separador (torch $t, modelo $modelo)")
    }
}

if ($Solo -in 'todo', 'acordes') {
    Titulo '6. Motor de acordes (tools\acordes)'
    $externo = LeerEnv 'CHORDS_PYTHON'
    if ($todo -and $externo -and (Test-Path -LiteralPath $externo)) {
        Ok "El .env usa un Python de acordes propio ($externo)."
    } else {
        $py = NuevoVenv 'acordes'
        InstalarTorch $py $false
        Paso 'Instalando librosa y demás (requirements.txt)' { & $py -m pip install -r "$Raiz\tools\acordes\requirements.txt" --disable-pip-version-check } 'revisa tu conexión y vuelve a intentarlo.'
        Paso 'Descargando los modelos BTC (12 MB cada uno)' { & $py "$Raiz\tools\acordes\descargar_modelos.py" } 'revisa tu conexión y vuelve a intentarlo.'
        $t = EstadoTorch $py 'acordes'
        Ok "Acordes listos: torch $t"
        $Resumen.Add("Acordes en tools\acordes (torch $t)")
    }

    # Cambio de tono (tools\afinacion): usa este mismo Python (librosa + pyrubberband,
    # ya en requirements.txt) y el programa rubberband oficial (GPL, breakfastquay.com).
    $rb = "$Raiz\tools\afinacion\bin\rubberband.exe"
    if (Test-Path -LiteralPath $rb) {
        Ok 'rubberband ya instalado (tools\afinacion\bin)'
    } else {
        $zip = Join-Path $env:TEMP 'acr-rubberband.zip'
        $tmp = Join-Path $env:TEMP 'acr-rubberband'
        Write-Host '  -> Descargando rubberband 4.0.0 (1,7 MB, breakfastquay.com)'
        try {
            Invoke-WebRequest -Uri 'https://breakfastquay.com/files/releases/rubberband-4.0.0-gpl-executable-windows.zip' -OutFile $zip -UseBasicParsing
            if (Test-Path -LiteralPath $tmp) { Remove-Item -LiteralPath $tmp -Recurse -Force }
            Expand-Archive -LiteralPath $zip -DestinationPath $tmp -Force
            New-Item -ItemType Directory -Force -Path "$Raiz\tools\afinacion\bin" | Out-Null
            Get-ChildItem -LiteralPath $tmp -Recurse -File | Copy-Item -Destination "$Raiz\tools\afinacion\bin" -Force
            Remove-Item -LiteralPath $zip, $tmp -Recurse -Force
            Ok 'rubberband instalado en tools\afinacion\bin'
        } catch {
            Aviso "No se pudo descargar rubberband ($($_.Exception.Message)). El cambio de tono usará librosa (peor calidad); vuelve a ejecutar instalar.bat más tarde."
        }
    }
    $Resumen.Add('Cambio de tono con rubberband en tools\afinacion\bin')
}

if ($Solo -in 'todo', 'youtube') {
    Titulo '7. Motor de YouTube (tools\youtube)'
    $py = NuevoVenv 'youtube'
    Paso 'Instalando yt-dlp y Deno (requirements.txt)' { & $py -m pip install --upgrade -r "$Raiz\tools\youtube\requirements.txt" --disable-pip-version-check } 'revisa tu conexión y vuelve a intentarlo.'
    $v = (& $py "$Raiz\tools\youtube\youtube.py" version) 2>$null
    Ok "YouTube listo $v"
    $Resumen.Add('YouTube en tools\youtube (yt-dlp + Deno)')
}

# ---------------------------------------------------------------- base de datos
if ($todo) {
    Titulo '8. Base de datos'
    Paso 'Creando las tablas (php artisan migrate)' { php artisan migrate --force } 'revisa que MySQL esté encendido y los datos DB_* del .env. Si la base de datos no existe, el usuario de MySQL necesita permiso para crearla (o créala tú con el mismo nombre que DB_DATABASE).'
    if ((LeerEnv 'APP_ENV') -eq 'local') {
        Paso 'Usuario demo (php artisan db:seed)' { php artisan db:seed --force } 'revisa el mensaje de arriba.'
        $Resumen.Add('Base de datos con el usuario demo (demo@acr.test / demo12345)')
    } else {
        Aviso 'APP_ENV no es "local": no se crea el usuario demo. Crea el tuyo con php artisan usuario:crear'
    }

    # Límites de subida (Herd)
    $subida = (php -r 'echo ini_get(''upload_max_filesize'');') 2>$null
    $post = (php -r 'echo ini_get(''post_max_size'');') 2>$null
    $ini = ((php --ini) 2>$null | Select-String 'Loaded Configuration File' | ForEach-Object { ($_ -split ':\s+', 2)[1] }) | Select-Object -First 1
    function EnMb($v) { if ($v -match '^(\d+)\s*([KMG]?)') { $n = [int]$Matches[1]; switch ($Matches[2]) { 'G' { return $n * 1024 } 'K' { return [int]($n / 1024) } 'M' { return $n } default { return [int]($n / 1MB) } } }; return 0 }
    if ((EnMb $subida) -lt 256 -or (EnMb $post) -lt 260) {
        $AMano.Add("Subir los límites de PHP (ahora upload_max_filesize=$subida, post_max_size=$post) en $ini : upload_max_filesize = 256M y post_max_size = 260M. Ver README, «Ajustes de Herd».")
    } else { Ok "Límites de subida de PHP: $subida / $post" }
    $nginx = "$env:USERPROFILE\.config\herd\config\nginx\herd.conf"
    if (Test-Path $nginx) {
        $m = Select-String -Path $nginx -Pattern 'client_max_body_size\s+(\d+)M' | Select-Object -First 1
        if (-not $m -or [int]$m.Matches[0].Groups[1].Value -lt 260) { $AMano.Add("Poner client_max_body_size 260M; en $nginx y reiniciar Herd. Ver README, «Ajustes de Herd».") }
        else { Ok "Límite de nginx (Herd): $($m.Matches[0].Groups[1].Value)M" }
    }
}

# ---------------------------------------------------------------- resumen
Titulo 'Listo'
foreach ($r in $Resumen) { Write-Host "  [OK] $r" -ForegroundColor Green }
if ($todo) {
    $url = LeerEnv 'APP_URL'
    $AMano.Add("Que Herd sirva la carpeta: si no está dentro de la carpeta de sitios de Herd (Herd > Sites), en esta carpeta ejecuta: herd link $((Split-Path -Leaf $Raiz).ToLower())")
    $AMano.Add('Abrir iniciar.bat (deja abiertas sus 3 ventanas) y entrar en ' + $url)
    $AMano.Add('Entrar con demo@acr.test / demo12345 y cambiar la contraseña (Configuración > Contraseña), o crear tu usuario: php artisan usuario:crear')
}
if ($AMano.Count) {
    Write-Host ''
    Write-Host '  Falta hacer a mano:' -ForegroundColor Yellow
    $i = 1
    foreach ($a in $AMano) { Write-Host "   $i. $a" -ForegroundColor Yellow; $i++ }
}
Pausar
exit 0
