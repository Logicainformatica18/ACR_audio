<?php

// Hace de tools/separador/guitarras.py en los tests: PHP lo ejecuta con los
// mismos argumentos. Crea guitar_lead y guitar_rhythm en --salida; si el audio
// de entrada contiene "FALLA", termina con error como lo haría el script real.
$out = $argv[array_search('--salida', $argv) + 1];
$format = strtolower($argv[array_search('--formato', $argv) + 1] ?? 'flac');

// Si el audio contiene "SIN_MEMORIA": falla como CUDA tantas veces como diga el
// archivo "oom_fallos" de su carpeta (luego funciona).
if (str_contains((string) @file_get_contents($argv[1]), 'SIN_MEMORIA')) {
    $counter = dirname($argv[1]).DIRECTORY_SEPARATOR.'oom_fallos';
    $left = (int) @file_get_contents($counter);
    if ($left > 0) {
        file_put_contents($counter, (string) ($left - 1));
        fwrite(STDERR, "fatal   : Memory allocation failure\n");
        exit(1);
    }
}

if (str_contains((string) @file_get_contents($argv[1]), 'FALLA')) {
    fwrite(STDERR, "Error: El modelo no encaja con la implementación instalada.\n");
    exit(2);
}

echo "Dispositivo: cuda (GPU falsa)\nProgreso:  40%|\n";
foreach (['guitar_lead', 'guitar_rhythm'] as $stem) {
    file_put_contents($out.DIRECTORY_SEPARATOR.$stem.'.'.$format, $stem);
}
echo "Progreso: 100%|\nListo\n";
