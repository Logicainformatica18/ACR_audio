<?php

// "Archivo original" que hace de audio-separator sin memoria (como en el test,
// PHP lo ejecuta en lugar del .exe). Falla como CUDA tantas veces como diga el
// archivo "oom_fallos" de su carpeta y después separa bien.
file_put_contents(__DIR__.DIRECTORY_SEPARATOR.'intentos', 'x', FILE_APPEND); // para contar ejecuciones

// Con el archivo "error_normal" falla por otra cosa (eso no se reintenta).
if (is_file(__DIR__.DIRECTORY_SEPARATOR.'error_normal')) {
    fwrite(STDERR, "RuntimeError: el archivo del modelo está dañado\n");
    exit(1);
}

$counter = __DIR__.DIRECTORY_SEPARATOR.'oom_fallos';
$left = (int) @file_get_contents($counter);
if ($left > 0) {
    file_put_contents($counter, (string) ($left - 1));
    echo "Paso 1: cargando modelo\n 10%|#         | 1/10\n";
    fwrite(STDERR, "fatal   : Memory allocation failure\ntorch.AcceleratorError: CUDA error: unknown error\n");
    exit(1);
}

$out = $argv[array_search('--output_dir', $argv) + 1];
foreach (['Vocals', 'Drums', 'Bass', 'Guitar', 'Piano', 'Other'] as $stem) {
    file_put_contents($out.DIRECTORY_SEPARATOR.'original_('.$stem.')_htdemucs_6s.flac', 'falso');
}
echo " 50%|#####     | 1/2\n100%|##########| 2/2\n";
