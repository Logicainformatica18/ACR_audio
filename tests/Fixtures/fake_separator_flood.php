<?php

// "Archivo original" que simula un audio-separator MUY hablador: escribe unos
// 24 MB por la salida normal y por la de errores a la vez (barras de progreso
// con \r, avisos de CUDA...). Si PHP no leyera las dos a la vez (o leyera por
// tuberías que se llenan), el proceso se quedaría bloqueado escribiendo.
// Al final crea las pistas como el real.
$line = str_repeat('x', 1000);
for ($i = 1; $i <= 12_000; $i++) {
    fwrite(STDOUT, "\r".sprintf('%3d', intdiv($i * 100, 12_000))."%|#####     | {$i}/12000 {$line}");
    fwrite(STDERR, "UserWarning: aviso falso número {$i} {$line}\n");
}
fwrite(STDOUT, "\n100%|##########| 12000/12000\n");

$out = $argv[array_search('--output_dir', $argv) + 1];
foreach (['Vocals', 'Drums', 'Bass', 'Guitar', 'Piano', 'Other'] as $stem) {
    file_put_contents($out.DIRECTORY_SEPARATOR.'original_('.$stem.')_htdemucs_6s.flac', 'falso');
}
file_put_contents(__DIR__.DIRECTORY_SEPARATOR.'pid', (string) getmypid());
