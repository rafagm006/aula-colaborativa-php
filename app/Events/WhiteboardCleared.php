<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class WhiteboardCleared implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public int $whiteboardId, public int $version) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('board.'.$this->whiteboardId)];
    }

    public function broadcastAs(): string
    {
        return 'board.cleared';
    }

    /** @return array{event: string, board_id: int, version: int} */
    public function broadcastWith(): array
    {
        return [
            'event' => 'board.cleared',
            'board_id' => $this->whiteboardId,
            'version' => $this->version,
        ];
    }
}
