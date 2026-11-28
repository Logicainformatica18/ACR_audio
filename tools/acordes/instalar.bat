@echo off
rem Instala o repara solo el motor de acordes (carpeta .venv de tools/acordes).
rem Es lo mismo que: instalar.bat -Solo acordes
chcp 65001 >nul
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0..\..\instalar.ps1" -Solo acordes %*
exit /b %errorlevel%
