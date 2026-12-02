<?php

namespace App\Jobs;

use App\WhiteboardSnapshotter;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class CompactWhiteboard implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [1, 5, 15, 60];

    public int $timeout = 60;

    public int $uniqueFor = 180;

    public function __construct(public int $whiteboardId) {}

    public function handle(WhiteboardSnapshotter $snapshotter): void
    {
        $snapshotter->compact($this->whiteboardId);
    }

    public function uniqueId(): string
    {
        return 'whiteboard-snapshot-'.$this->whiteboardId;
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Falló la compactación de un pizarrón.', [
            'whiteboard_id' => $this->whiteboardId,
            'exception_class' => $exception ? $exception::class : null,
        ]);
    }
}
