@echo off
rem ==================================================================
rem  ACR Audio - instalacion. Doble clic aqui.
rem  Abre instalar.ps1 con PowerShell (sin cambiar la politica de
rem  ejecucion del sistema: solo para este script). Admite las mismas
rem  opciones, por ejemplo:  instalar.bat -BaseDatos audio -Cpu
rem ==================================================================
chcp 65001 >nul
cd /d "%~dp0"
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0instalar.ps1" %*
exit /b %errorlevel%
