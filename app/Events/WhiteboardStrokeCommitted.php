<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class WhiteboardStrokeCommitted implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<int, array{x: float|int, y: float|int}>  $points
     */
    public function __construct(
        public int $whiteboardId,
        public int $version,
        public string $clientStrokeId,
        public array $points,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('board.'.$this->whiteboardId)];
    }

    public function broadcastAs(): string
    {
        return 'board.stroke.committed';
    }

    /** @return array{event: string, board_id: int, version: int, client_stroke_id: string, points: array<int, array{x: float|int, y: float|int}>} */
    public function broadcastWith(): array
    {
        return [
            'event' => 'board.stroke.committed',
            'board_id' => $this->whiteboardId,
            'version' => $this->version,
            'client_stroke_id' => $this->clientStrokeId,
            'points' => $this->points,
        ];
    }
}
