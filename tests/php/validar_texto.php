<?php
declare(strict_types=1);
require dirname(__DIR__, 2).'/web/includes/Texto.php';

$casos = [
    '' => 0,
    'MultiPro' => 8,
    'Reactivación' => 12,
    'áéíóúñ' => 6,
];

foreach ($casos as $texto => $esperada) {
    $obtenida = Texto::longitud($texto);
    if ($obtenida !== $esperada) {
        throw new RuntimeException("Longitud incorrecta: se esperaban $esperada caracteres y se obtuvieron $obtenida.");
    }
}

echo "OK: ".count($casos)." longitudes UTF-8 validadas.\n";
