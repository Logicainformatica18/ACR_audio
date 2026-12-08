@echo off
setlocal
chcp 65001 >nul
cd /d "%~dp0"

rem ==================================================================
rem  ACR Audio - arranca los TRES trabajadores de la cola, cada uno en
rem  su propia ventana:
rem    1) Separacion de pistas  (cola "separation", usa la GPU)
rem    2) Acordes               (cola "acordes", en paralelo)
rem    3) Descargas de YouTube  (cola "descargas", en paralelo)
rem  Uso interno: iniciar.bat separacion / acordes / descargas
rem
rem  IMPORTANTE: "php" de Herd es un .bat (php.bat). Por eso se llama con
rem  "call": sin call, al terminar php se cerraria la ventana entera en vez
rem  de volver al bucle que reinicia el worker.
rem ==================================================================

if /i "%~1"=="separacion" goto separacion
if /i "%~1"=="acordes" goto acordes
if /i "%~1"=="descargas" goto descargas

where php >nul 2>nul
if errorlevel 1 (
    echo No se encontro PHP. Abre Laravel Herd y vuelve a intentarlo.
    pause
    exit /b 1
)

start "ACR Audio - 1 SEPARACION de pistas (deja esta ventana abierta)" cmd /c ""%~f0" separacion"
start "ACR Audio - 2 ACORDES (deja esta ventana abierta)" cmd /c ""%~f0" acordes"
start "ACR Audio - 3 DESCARGAS de YouTube (deja esta ventana abierta)" cmd /c ""%~f0" descargas"

echo ==================================================================
echo  ACR Audio: se abrieron 3 ventanas. DEJALAS ABIERTAS las tres:
echo    1) SEPARACION de pistas
echo    2) ACORDES
echo    3) DESCARGAS de YouTube
echo  Web: http://acr_audio.test
echo ==================================================================
timeout /t 6 >nul
exit /b 0

:separacion
rem Sin "edicion rapida" de la consola: un clic en la ventana congelaria el
rem worker. cmd.exe restaura ese modo al terminar cada programa, asi que el
rem resto de esta seccion se ejecuta como hijo del script que lo desactiva.
if /i not "%~2"=="sin_edicion_rapida" (
    powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0tools\consola-sin-edicion-rapida.ps1" "%~f0" separacion sin_edicion_rapida
    if not errorlevel 9009 exit /b
)
title ACR Audio - 1 SEPARACION de pistas (deja esta ventana abierta)
echo ==================================================================
echo  ACR Audio - 1) SEPARACION de pistas
echo ==================================================================
echo  Separa las canciones que subas, de una en una, usando la GPU.
echo  DEJALA ABIERTA. Si la cierras, las canciones nuevas se quedan
echo  "En cola" hasta que la vuelvas a abrir (no se pierden).
echo  Para detenerla: cierra la ventana o pulsa Ctrl+C.
echo ==================================================================
echo.
where ffmpeg >nul 2>nul
if errorlevel 1 (
    echo AVISO: ffmpeg no esta en el PATH. audio-separator lo necesita.
    echo.
)
rem Si el worker se cierra por un error, se vuelve a arrancar a los 5 segundos.
:bucle_separacion
rem Reanuda lo que quedo a medias (ventanas cerradas, apagon...).
call php artisan audio:recuperar
call php artisan queue:work --queue=separation --sleep=2 --memory=512
echo.
echo El trabajador se detuvo. Reiniciando en 5 segundos... (Ctrl+C para salir)
timeout /t 5 /nobreak >nul
goto bucle_separacion

:acordes
rem Sin "edicion rapida" de la consola: un clic en la ventana congelaria el
rem worker. cmd.exe restaura ese modo al terminar cada programa, asi que el
rem resto de esta seccion se ejecuta como hijo del script que lo desactiva.
if /i not "%~2"=="sin_edicion_rapida" (
    powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0tools\consola-sin-edicion-rapida.ps1" "%~f0" acordes sin_edicion_rapida
    if not errorlevel 9009 exit /b
)
title ACR Audio - 2 ACORDES (deja esta ventana abierta)
echo ==================================================================
echo  ACR Audio - 2) ACORDES
echo ==================================================================
echo  Reconoce los acordes de cada cancion cuando termina de separarse,
echo  en paralelo a la separacion de las siguientes. DEJALA ABIERTA.
echo  Si la cierras, el analisis espera "En cola" hasta que la abras.
echo  Para detenerla: cierra la ventana o pulsa Ctrl+C.
echo ==================================================================
echo.
if not exist "tools\acordes\.venv\Scripts\python.exe" (
    echo AVISO: falta el motor de acordes. Ejecuta tools\acordes\instalar.bat
    echo.
)
:bucle_acordes
rem Reanuda lo que quedo a medias (ventanas cerradas, apagon...).
call php artisan audio:recuperar
call php artisan queue:work --queue=acordes --sleep=1 --memory=512
echo.
echo El trabajador se detuvo. Reiniciando en 5 segundos... (Ctrl+C para salir)
timeout /t 5 /nobreak >nul
goto bucle_acordes

:descargas
rem Sin "edicion rapida" de la consola: un clic en la ventana congelaria el
rem worker. cmd.exe restaura ese modo al terminar cada programa, asi que el
rem resto de esta seccion se ejecuta como hijo del script que lo desactiva.
if /i not "%~2"=="sin_edicion_rapida" (
    powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0tools\consola-sin-edicion-rapida.ps1" "%~f0" descargas sin_edicion_rapida
    if not errorlevel 9009 exit /b
)
title ACR Audio - 3 DESCARGAS de YouTube (deja esta ventana abierta)
echo ==================================================================
echo  ACR Audio - 3) DESCARGAS de YouTube
echo ==================================================================
echo  Descarga el audio de los videos de YouTube que agregues (en FLAC),
echo  de uno en uno. DEJALA ABIERTA. Si la cierras, las descargas
echo  esperan "En cola" hasta que la abras.
echo  Para detenerla: cierra la ventana o pulsa Ctrl+C.
echo ==================================================================
echo.
if not exist "tools\youtube\.venv\Scripts\python.exe" (
    echo AVISO: falta el motor de YouTube. Ejecuta tools\youtube\instalar.bat
    echo.
)
:bucle_descargas
rem Reanuda lo que quedo a medias (ventanas cerradas, apagon...).
call php artisan audio:recuperar
call php artisan queue:work --queue=descargas --sleep=2 --memory=512
echo.
echo El trabajador se detuvo. Reiniciando en 5 segundos... (Ctrl+C para salir)
timeout /t 5 /nobreak >nul
goto bucle_descargas
