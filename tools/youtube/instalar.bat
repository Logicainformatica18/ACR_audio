@echo off
rem Instala o repara solo el motor de youtube (carpeta .venv de tools/youtube).
rem Es lo mismo que: instalar.bat -Solo youtube
chcp 65001 >nul
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0..\..\instalar.ps1" -Solo youtube %*
exit /b %errorlevel%
