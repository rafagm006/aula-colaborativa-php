<?php

use App\Jobs\DiscoverDirtyWhiteboards;
use App\Jobs\PruneWhiteboardHistory;
use App\WhiteboardSnapshotHealth;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new DiscoverDirtyWhiteboards)
    ->name('whiteboards:discover-dirty')
    ->everyFifteenSeconds()
    ->withoutOverlapping();

Schedule::job(new PruneWhiteboardHistory)
    ->name('whiteboards:prune-history')
    ->dailyAt('02:00')
    ->withoutOverlapping();

Schedule::call(fn () => app(WhiteboardSnapshotHealth::class)->report())
    ->name('whiteboards:health')
    ->everyMinute()
    ->withoutOverlapping();

Artisan::command('whiteboards:health', function (WhiteboardSnapshotHealth $health): void {
    $metrics = $health->report();
    $this->table(['Metric', 'Value'], array_map(
        static fn (string $key, int|bool $value): array => [$key, $value ? (string) $value : '0'],
        array_keys($metrics),
        array_values($metrics),
    ));
})->purpose('Reporta retrasos y fallos de Jobs de snapshots en los logs locales');
