<?php

// Hace de tools/afinacion/afinacion.py en los tests: PHP lo ejecuta con los
// mismos argumentos y escribe los mismos eventos JSON. Si alguna pista contiene
// "FALLA", termina con error como lo haría el script real.
// Apunta los argumentos en args.json junto a la primera pista (para comprobarlos).

$args = array_slice($argv, 1);
$action = $args[0] ?? '';
$pairs = [];
foreach ($args as $a) {
    if (preg_match('/^([a-z_]+)=(.+)$/', $a, $m)) {
        $pairs[$m[1]] = $m[2];
    }
}
$opt = function (string $name) use ($args): ?string {
    $i = array_search($name, $args, true);

    return $i === false ? null : ($args[$i + 1] ?? null);
};
$emit = function (array $event) {
    echo json_encode($event)."\n";
    flush();
};

if ($pairs !== []) {
    file_put_contents(dirname(reset($pairs)).DIRECTORY_SEPARATOR.'args.json', json_encode($args));
}
foreach ($pairs as $path) {
    if (str_contains((string) @file_get_contents($path), 'FALLA')) {
        $emit(['tipo' => 'error', 'mensaje' => 'ValueError: audio dañado']);
        exit(1);
    }
}

$emit(['tipo' => 'progreso', 'pct' => 1]);

if ($action === 'detectar') {
    $emit(['tipo' => 'afinacion', 'cents' => 12.3, 'hz' => 443.1, 'confianza' => 0.82, 'en_440' => false]);
} elseif ($action === 'transponer') {
    $out = $opt('--salida');
    @mkdir($out, 0777, true);
    foreach ($pairs as $stem => $path) {
        file_put_contents($out.DIRECTORY_SEPARATOR.$stem.'.flac', 'transpuesta '.$stem.' '.$opt('--semitonos'));
        $emit(['tipo' => 'pista', 'pista' => $stem, 'semitonos' => 2, 'motor' => 'rubberband']);
    }
    file_put_contents($out.DIRECTORY_SEPARATOR.'mezcla.flac', 'mezcla');
    if (in_array('--corregir', $args, true)) {
        $emit(['tipo' => 'verificacion', 'cents' => 0.8, 'hz' => 440.2, 'ok' => true]);
    }
} elseif ($action === 'exportar') {
    $zip = new ZipArchive;
    $zip->open($opt('--zip'), ZipArchive::CREATE);
    foreach (glob($opt('--entrada').DIRECTORY_SEPARATOR.'*.flac') as $f) {
        $zip->addFromString($opt('--nombre').'_'.basename($f, '.flac').'.wav', 'wav');
    }
    $zip->close();
}

$emit(['tipo' => 'progreso', 'pct' => 100]);
$emit(['tipo' => 'fin']);
