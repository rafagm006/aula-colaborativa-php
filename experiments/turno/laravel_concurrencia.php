<?php

declare(strict_types=1);

use App\ClassroomMembership;
use App\LeaseBusyException;
use App\WhiteboardLease;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$path = tempnam(sys_get_temp_dir(), 'lease_');
config(['database.connections.sqlite.database' => $path]);
DB::purge('sqlite');
function check(bool $ok, string $reason): void
{
    if (! $ok) {
        throw new RuntimeException($reason);
    }
}
function parallel(string $path, array $tasks): array
{
    $start = microtime(true) + 2;
    $processes = [];
    foreach ($tasks as [$operation, $token, $generation]) {
        $pipes = [];
        $process = proc_open([PHP_BINARY, __DIR__.'/laravel_worker.php', $path, (string) $start, $operation, $token, (string) $generation], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        check(is_resource($process), 'No se pudo iniciar un proceso');
        $processes[] = [$process, $pipes];
    }
    $results = [];
    foreach ($processes as [$process, $pipes]) {
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        check(proc_close($process) === 0, 'Proceso falló: '.$err);
        $results[] = $out;
    }

    return array_count_values($results);
}
try {
    check(Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]) === 0, 'Migración falló');
    DB::table('users')->insert(['id' => 1, 'name' => 'Prueba', 'email' => 'local@example.invalid', 'password' => 'no-autenticable']);
    DB::table('classrooms')->insert(['id' => 1, 'name' => 'Prueba']);
    DB::table('classroom_memberships')->insert(['classroom_id' => 1, 'user_id' => 1]);
    DB::table('classroom_sessions')->insert(['id' => 1, 'classroom_id' => 1]);
    DB::table('whiteboards')->insert(['id' => 1, 'classroom_session_id' => 1]);
    $acquisition = parallel($path, array_fill(0, 8, ['acquire', '', 0]));
    check(($acquisition['acquire:success'] ?? 0) === 1, 'La carrera de adquisición no tuvo exactamente un ganador');
    check(($acquisition['acquire:error'] ?? 0) === 0, 'Error inesperado en adquisición');
    $row = DB::table('whiteboard_leases')->where('whiteboard_id', 1)->first();
    check($row !== null && (int) $row->generation === 1 && (int) $row->user_id === 1, 'Estado tras adquisición incoherente');
    DB::table('whiteboard_leases')->where('whiteboard_id', 1)->update(['expires_at' => 0]);
    $service = new WhiteboardLease(new ClassroomMembership);
    $lease = $service->acquire(1, 1, 60);
    check($lease !== null, 'Preparación de renovación falló');
    $tasks = array_fill(0, 4, ['renew', $lease['token'], $lease['generation']]);
    $tasks[] = ['acquire', '', 0];
    $renewal = parallel($path, $tasks);
    check(($renewal['renew:error'] ?? 0) === 0, 'Error inesperado en renovación');
    check(($renewal['acquire:success'] ?? 0) === 0 && ($renewal['acquire:error'] ?? 0) === 0, 'Adquisición durante concesión vigente');
    check((int) DB::table('whiteboard_leases')->where('whiteboard_id', 1)->value('generation') === $lease['generation'], 'Una adquisición desplazó la concesión vigente');
    DB::table('classroom_sessions')->insert(['id' => 2, 'classroom_id' => 1]);
    DB::table('whiteboards')->insert(['id' => 2, 'classroom_session_id' => 2]);
    $locker = new PDO('sqlite:'.$path);
    $locker->exec('BEGIN IMMEDIATE');
    DB::statement('PRAGMA busy_timeout = 50');
    $failed = false;
    try {
        $service->acquire(1, 2, 60);
    } catch (LeaseBusyException $e) {
        $message = strtolower($e->getMessage());
        $failed = $e->getPrevious() !== null;
    } finally {
        $locker->exec('ROLLBACK');
    }
    check($failed, 'No se detectó bloqueo SQLite');
    check(! DB::table('whiteboard_leases')->where('whiteboard_id', 2)->exists(), 'Quedó una concesión parcial tras el error');
    check(DB::transactionLevel() === 0, 'Quedó transacción abierta');
    check(DB::selectOne('PRAGMA integrity_check')->integrity_check === 'ok', 'Integridad SQLite falló');
    echo 'Adquisición: '.json_encode($acquisition).'; renovación y adquisición: '.json_encode($renewal)."; rollback ante bloqueo e integridad: ok\n";
} finally {
    DB::disconnect('sqlite');
    @unlink($path);
}
