<?php

require __DIR__.'/Turno.php';

[$script, $ruta, $inicio, $token, $modo] = array_pad($argv, 5, 'adquirir');
$db = new PDO('sqlite:'.$ruta);
$turno = new Turno($db);
while (microtime(true) < (float) $inicio) {
    usleep(1000);
}
$resultado = $modo === 'renovar-vencido'
    ? $turno->renovar('limite', 'dueño', 1, 110, 10)
    : ($modo === 'adquirir-vencido'
        ? $turno->adquirir('limite', 'nuevo', 110, 10) !== null
        : $turno->adquirir('concurrencia', $token, time(), 30) !== null);
echo $resultado ? '1' : '0';
