<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class PruneWhiteboardHistory implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private const BATCH_SIZE = 500;

    private const MAX_REDACTED_PAYLOADS_PER_RUN = 5000;

    private const MAX_PURGED_OPERATIONS_PER_RUN = 5000;

    private const MAX_CLOSED_BOARDS_PER_RUN = 25;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60];

    public int $timeout = 60;

    public int $uniqueFor = 3600;

    public function handle(): void
    {
        $redactedPayloads = 0;
        $cutoff = now()->subDays(7);

        DB::table('whiteboard_strokes as operations')
            ->join('whiteboard_snapshots as previous', function ($join): void {
                $join->on('previous.whiteboard_id', '=', 'operations.whiteboard_id')
                    ->where('previous.slot', '=', 'previous');
            })
            ->where('operations.operation_type', '=', 'stroke')
            ->whereNotNull('operations.points')
            ->whereColumn('operations.version', '<=', 'previous.version')
            ->where('operations.created_at', '<', $cutoff)
            ->select('operations.id as id')
            ->orderBy('operations.id')
            ->chunkById(self::BATCH_SIZE, function ($operations) use (&$redactedPayloads): ?bool {
                $ids = $operations->pluck('id')->all();
                $redactedPayloads += DB::table('whiteboard_strokes')
                    ->whereIn('id', $ids)
                    ->whereNotNull('points')
                    ->update(['points' => null]);

                return $redactedPayloads < self::MAX_REDACTED_PAYLOADS_PER_RUN ? null : false;
            }, 'operations.id', 'id');

        $purgedBoards = 0;
        $purgedOperations = 0;
        $closedCutoff = now()->subDays(30);

        $compactionsRequested = 0;
        DB::table('whiteboards as boards')
            ->join('classroom_sessions as sessions', 'sessions.id', '=', 'boards.classroom_session_id')
            ->leftJoin('whiteboard_snapshots as current', function ($join): void {
                $join->on('current.whiteboard_id', '=', 'boards.id')
                    ->where('current.slot', '=', 'current');
            })
            ->where('sessions.status', '=', 'closed')
            ->whereNotNull('sessions.closed_at')
            ->where('sessions.closed_at', '<=', $closedCutoff)
            ->where('boards.version', '>', 0)
            ->where(function ($query): void {
                $query->whereNull('current.whiteboard_id')
                    ->orWhereColumn('current.version', '<', 'boards.version');
            })
            ->select('boards.id as id')
            ->orderBy('boards.id')
            ->chunkById(self::MAX_CLOSED_BOARDS_PER_RUN, function ($boards) use (&$compactionsRequested): ?bool {
                foreach ($boards as $board) {
                    CompactWhiteboard::dispatch((int) $board->id);
                    $compactionsRequested++;
                }

                return $compactionsRequested < self::MAX_CLOSED_BOARDS_PER_RUN ? null : false;
            }, 'boards.id', 'id');

        DB::table('whiteboards as boards')
            ->join('classroom_sessions as sessions', 'sessions.id', '=', 'boards.classroom_session_id')
            ->join('whiteboard_snapshots as current', function ($join): void {
                $join->on('current.whiteboard_id', '=', 'boards.id')
                    ->where('current.slot', '=', 'current');
            })
            ->where('sessions.status', '=', 'closed')
            ->whereNotNull('sessions.closed_at')
            ->where('sessions.closed_at', '<=', $closedCutoff)
            ->whereColumn('current.version', '>=', 'boards.version')
            ->select('boards.id as id')
            ->orderBy('boards.id')
            ->chunkById(self::MAX_CLOSED_BOARDS_PER_RUN, function ($boards) use (&$purgedBoards, &$purgedOperations): ?bool {
                foreach ($boards as $board) {
                    while ($purgedOperations < self::MAX_PURGED_OPERATIONS_PER_RUN) {
                        $ids = DB::table('whiteboard_strokes')
                            ->where('whiteboard_id', $board->id)
                            ->orderBy('id')
                            ->limit(min(self::BATCH_SIZE, self::MAX_PURGED_OPERATIONS_PER_RUN - $purgedOperations))
                            ->pluck('id')
                            ->all();

                        if ($ids === []) {
                            break;
                        }

                        $purgedOperations += DB::table('whiteboard_strokes')->whereIn('id', $ids)->delete();
                    }

                    $hasRemainingOperations = DB::table('whiteboard_strokes')
                        ->where('whiteboard_id', $board->id)
                        ->exists();
                    if (! $hasRemainingOperations) {
                        DB::table('whiteboard_snapshots')->where('whiteboard_id', $board->id)->delete();
                        $purgedBoards++;
                    }

                    if ($purgedOperations >= self::MAX_PURGED_OPERATIONS_PER_RUN) {
                        return false;
                    }
                }

                return $purgedBoards < self::MAX_CLOSED_BOARDS_PER_RUN ? null : false;
            }, 'boards.id', 'id');

        if ($redactedPayloads > 0 || $purgedBoards > 0 || $compactionsRequested > 0) {
            Log::info('Terminó la retención del pizarrón.', [
                'redacted_payloads' => $redactedPayloads,
                'purged_operations' => $purgedOperations,
                'purged_boards' => $purgedBoards,
                'compactions_requested' => $compactionsRequested,
            ]);
        }
    }

    public function uniqueId(): string
    {
        return 'whiteboard-history-retention';
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Falló la retención del historial de pizarrones.', [
            'exception_class' => $exception ? $exception::class : null,
        ]);
    }
}
