<?php

// "Archivo original" que hace de audio-separator escribiendo WAV de 24 bits de
// verdad (como hace ahora en la carpeta de trabajo), con sus nombres reales.
// El test sustituye getenv('ACR_FIXTURES') por la ruta de tests/Fixtures.
require getenv('ACR_FIXTURES').DIRECTORY_SEPARATOR.'wav24.php';
$out = $argv[array_search('--output_dir', $argv) + 1];
$format = $argv[array_search('--output_format', $argv) + 1];
file_put_contents(__DIR__.DIRECTORY_SEPARATOR.'formato', $format);
foreach (['vocals', 'drums', 'bass', 'guitar', 'piano', 'other'] as $stem) {
    acr_write_wav24($out.DIRECTORY_SEPARATOR.$stem.'.wav');
}
echo "100%|##########| 2/2\n";
