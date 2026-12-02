<?php

require __DIR__.'/Turno.php';
function verificar(bool $condicion, string $mensaje): void
{
    if (! $condicion) {
        throw new RuntimeException($mensaje);
    }
}
$ruta = tempnam(sys_get_temp_dir(), 'turno_');
try {
    $turno = new Turno(new PDO('sqlite:'.$ruta));
    $primero = $turno->adquirir('a', 'mismo', 100, 10);
    verificar($primero === 1, 'primera generación');
    verificar($turno->adquirir('a', 'otro', 109, 10) === null, 'exclusión');
    verificar(! $turno->renovar('a', 'otro', $primero, 109, 20), 'renovación ajena');
    verificar($turno->renovar('a', 'mismo', $primero, 109, 20), 'renovación legítima');
    verificar($turno->adquirir('a', 'otro', 110, 10) === null, 'renovación conserva exclusividad');
    verificar(! $turno->renovar('a', 'mismo', $primero, 129, 20), 'no renovar al vencer');
    $segundo = $turno->adquirir('a', 'mismo', 129, 10);
    verificar($segundo === 2, 'nueva generación incluso con mismo token');
    verificar(! $turno->renovar('a', 'mismo', $primero, 130, 20), 'no renovar generación obsoleta');
    verificar(! $turno->liberar('a', 'mismo', $primero, 130), 'no liberar generación obsoleta');
    verificar($turno->liberar('a', 'mismo', $segundo, 130), 'liberación legítima');
    verificar($turno->adquirir('a', 'mismo', 130, 10) === 3, 'generación persiste tras liberar');
    $inicio = microtime(true) + 1.0;
    $procesos = [];
    for ($i = 0; $i < 8; $i++) {
        $pipes = [];
        $p = proc_open([PHP_BINARY, __DIR__.'/worker.php', $ruta, (string) $inicio, "token-$i"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($p)) {
            throw new RuntimeException('No se pudo iniciar proceso');
        }
        $procesos[] = [$p, $pipes];
    }
    $resultados = [];
    foreach ($procesos as [$p, $pipes]) {
        $salida = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        verificar(proc_close($p) === 0, 'Error de proceso: '.$error);
        $resultados[] = $salida;
    }
    verificar(count(array_filter($resultados, fn ($r) => $r === '1')) === 1, 'Debe ganar exactamente un proceso');
    verificar(count(array_filter($resultados, fn ($r) => $r === '0')) === 7, 'Deben perder siete procesos');
    verificar($turno->adquirir('limite', 'dueño', 100, 10) === 1, 'preparar límite');
    $inicioLimite = microtime(true) + 1.0;
    $limite = [];
    foreach (['renovar-vencido', 'adquirir-vencido'] as $modo) {
        $pipes = [];
        $proceso = proc_open([PHP_BINARY, __DIR__.'/worker.php', $ruta, (string) $inicioLimite, 'ignorado', $modo], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        verificar(is_resource($proceso), 'No se pudo iniciar proceso');
        $limite[] = [$proceso, $pipes];
    }
    $salidas = [];
    foreach ($limite as [$proceso, $pipes]) {
        $salidas[] = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        verificar(proc_close($proceso) === 0, 'Error de proceso: '.$error);
    }
    verificar($salidas === ['0', '1'], 'Al vencer falla renovación y gana adquisición');
    echo "OK: exclusión, renovación, vencimiento, generaciones y 8 procesos concurrentes (1 ganador).\n";
} finally {
    @unlink($ruta);
}
