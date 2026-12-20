<?php

// Hace de tools/afinacion/afinacion.py en los tests: PHP lo ejecuta con los
// mismos argumentos y escribe los mismos eventos JSON. Si alguna pista contiene
// "FALLA", termina con error como lo haría el script real.
// Apunta los argumentos en args.json junto a la primera pista (para comprobarlos).

$args = array_slice($argv, 1);
$pairs = [];
foreach ($args as $a) {
    if (preg_match('/^([a-z_]+)=(.+)$/', $a, $m)) {
        $pairs[$m[1]] = $m[2];
    }
}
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
$emit(['tipo' => 'afinacion', 'cents' => 12.3, 'hz' => 443.1, 'confianza' => 0.82, 'en_440' => false]);
$emit(['tipo' => 'progreso', 'pct' => 100]);
$emit(['tipo' => 'fin']);
