# Desactiva el "Modo de edición rápida" (QuickEdit) de la ventana de consola y
# después ejecuta en ella el comando indicado (el worker de iniciar.bat).
#
# Con ese modo, un clic dentro de la ventana empieza a seleccionar texto y
# CONGELA el programa que escribe en ella (el worker de la cola) hasta pulsar
# una tecla. Solo afecta a esta ventana mientras esté abierta; no cambia la
# configuración de Windows. Copiar texto sigue siendo posible (clic derecho).
#
# Por qué el worker se lanza DESDE aquí: cmd.exe restaura el modo de la consola
# al terminar cada programa, así que cambiarlo en un paso aparte no dura. Los
# procesos hijos de este script (y sus nietos) sí heredan el modo nuevo.
#
#   powershell -File consola-sin-edicion-rapida.ps1 "C:\ruta\iniciar.bat" separacion sin_edicion_rapida
$ErrorActionPreference = 'SilentlyContinue'
$firma = @'
[DllImport("kernel32.dll", SetLastError = true)] public static extern IntPtr GetStdHandle(int nStdHandle);
[DllImport("kernel32.dll", SetLastError = true)] public static extern bool GetConsoleMode(IntPtr hConsoleHandle, out uint lpMode);
[DllImport("kernel32.dll", SetLastError = true)] public static extern bool SetConsoleMode(IntPtr hConsoleHandle, uint dwMode);
'@
$k = Add-Type -MemberDefinition $firma -Name 'Consola' -Namespace 'AcrAudio' -PassThru
$entrada = $k::GetStdHandle(-10)   # STD_INPUT_HANDLE
$modo = [uint32]0
if ($k::GetConsoleMode($entrada, [ref]$modo)) {
    $ENABLE_QUICK_EDIT_MODE = 0x0040
    $ENABLE_EXTENDED_FLAGS = 0x0080
    $nuevo = ($modo -band (-bnot $ENABLE_QUICK_EDIT_MODE)) -bor $ENABLE_EXTENDED_FLAGS
    if ($k::SetConsoleMode($entrada, [uint32]$nuevo)) {
        Write-Host ' Modo de edicion rapida desactivado: un clic en esta ventana ya no la congela.'
    }
}

if ($args.Count -gt 0) {
    # Mismo modo de consola para el .bat y el worker (comparten esta ventana).
    $resto = ($args | Select-Object -Skip 1) -join ' '
    $p = Start-Process -FilePath $env:ComSpec -ArgumentList "/c `"`"$($args[0])`" $resto`"" -NoNewWindow -Wait -PassThru
    exit $p.ExitCode
}
