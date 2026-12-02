<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class DiscoverDirtyWhiteboards implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [1, 5, 15];

    public int $timeout = 30;

    public int $uniqueFor = 120;

    public function handle(): void
    {
        DB::table('whiteboards as boards')
            ->join('classroom_sessions as sessions', 'sessions.id', '=', 'boards.classroom_session_id')
            ->leftJoin('whiteboard_snapshots as snapshots', function ($join): void {
                $join->on('snapshots.whiteboard_id', '=', 'boards.id')
                    ->where('snapshots.slot', '=', 'current');
            })
            ->where(function ($query): void {
                $query->where(function ($open): void {
                    $open->where('sessions.status', '=', 'open')
                        ->where(function ($dirty): void {
                            $dirty->whereNull('snapshots.whiteboard_id')
                                ->orWhereColumn('boards.version', '>', 'snapshots.version');
                        });
                })->orWhere(function ($recentlyClosed): void {
                    $recentlyClosed->where('sessions.status', '=', 'closed')
                        ->whereNotNull('sessions.closed_at')
                        ->where('sessions.closed_at', '>', now()->subDays(30))
                        ->where(function ($dirty): void {
                            $dirty->whereNull('snapshots.whiteboard_id')
                                ->orWhereColumn('boards.version', '>', 'snapshots.version');
                        });
                });
            })
            ->where('boards.version', '>', 0)
            ->select('boards.id')
            ->orderBy('boards.id')
            ->chunkById(100, function ($boards): void {
                foreach ($boards as $board) {
                    CompactWhiteboard::dispatch((int) $board->id);
                }
            }, 'boards.id', 'id');
    }

    public function uniqueId(): string
    {
        return 'whiteboard-snapshot-discovery';
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('No se pudieron localizar pizarrones para snapshot.', [
            'exception_class' => $exception ? $exception::class : null,
        ]);
    }
}
