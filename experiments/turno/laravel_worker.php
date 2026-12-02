<?php

declare(strict_types=1);

use App\ClassroomMembership;
use App\LeaseBusyException;
use App\WhiteboardLease;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[$script, $path, $start, $operation, $token, $generation] = $argv;
config(['database.connections.sqlite.database' => $path]);
DB::purge('sqlite');
while (microtime(true) < (float) $start) {
    usleep(1000);
}
try {
    $service = new WhiteboardLease(new ClassroomMembership);
    $result = $operation === 'acquire'
        ? $service->acquire(1, 1, 60) !== null
        : $service->renew(1, 1, $token, (int) $generation, 60);
    echo $operation.':'.($result ? 'success' : 'denied');
} catch (Throwable $e) {
    $message = strtolower($e->getMessage());
    echo $operation.':'.($e instanceof LeaseBusyException ? 'busy' : 'error');
}
