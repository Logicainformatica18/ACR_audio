@echo off
rem Instala o repara solo el motor de separador (carpeta .venv de tools/separador).
rem Es lo mismo que: instalar.bat -Solo separador
chcp 65001 >nul
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0..\..\instalar.ps1" -Solo separador %*
exit /b %errorlevel%
