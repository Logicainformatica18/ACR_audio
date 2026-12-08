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

// "COLGADO": avanza un poco y se queda quieto sin salida (como un CUDA trabado).
// Apunta su PID para que el test compruebe que se terminó de verdad.
if (str_contains((string) @file_get_contents($argv[1]), 'COLGADO')) {
    file_put_contents(dirname($argv[1]).DIRECTORY_SEPARATOR.'pid', (string) getmypid());
    echo "Progreso:  27%|\n";
    flush();
    sleep(60);
    exit(0);
}

// "MUCHA_SALIDA": unos 16 MB por las dos salidas a la vez antes de terminar bien.
if (str_contains((string) @file_get_contents($argv[1]), 'MUCHA_SALIDA')) {
    $line = str_repeat('y', 1000);
    for ($i = 1; $i <= 8_000; $i++) {
        fwrite(STDOUT, "\rProgreso: ".sprintf('%3d', intdiv($i * 100, 8_000))."%| {$line}");
        fwrite(STDERR, "aviso {$i} {$line}\n");
    }
    echo "\n";
}

echo "Dispositivo: cuda (GPU falsa) con fp16 · torch 2.11.0+cu128\nProgreso:  40%|\n";
foreach (['guitar_lead', 'guitar_rhythm'] as $stem) {
    if ($format === 'wav') {
        // Como el real con --formato WAV --pcm24: WAV de 24 bits de verdad.
        require_once __DIR__.DIRECTORY_SEPARATOR.'wav24.php';
        acr_write_wav24($out.DIRECTORY_SEPARATOR.$stem.'.wav');
    } else {
        file_put_contents($out.DIRECTORY_SEPARATOR.$stem.'.'.$format, $stem);
    }
}
echo "Progreso: 100%|\nListo\n";
