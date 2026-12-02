<?php

namespace App;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WhiteboardSnapshotHealth
{
    /** @return array{stale_boards: int, max_snapshot_lag_seconds: int, pending_jobs: int, oldest_pending_seconds: int, failed_jobs: int, warning: bool} */
    public function report(): array
    {
        $now = now();
        $snapshotRows = DB::table('whiteboards as boards')
            ->join('classroom_sessions as sessions', 'sessions.id', '=', 'boards.classroom_session_id')
            ->leftJoin('whiteboard_snapshots as current', function ($join): void {
                $join->on('current.whiteboard_id', '=', 'boards.id')
                    ->where('current.slot', '=', 'current');
            })
            ->where('boards.version', '>', 0)
            ->where(function ($query): void {
                $query->where(function ($open): void {
                    $open->where('sessions.status', '=', 'open')
                        ->where(function ($dirty): void {
                            $dirty->whereNull('current.whiteboard_id')
                                ->orWhereColumn('boards.version', '>', 'current.version');
                        });
                })->orWhere(function ($recentlyClosed): void {
                    $recentlyClosed->where('sessions.status', '=', 'closed')
                        ->whereNotNull('sessions.closed_at')
                        ->where('sessions.closed_at', '>', now()->subDays(30))
                        ->where(function ($dirty): void {
                            $dirty->whereNull('current.whiteboard_id')
                                ->orWhereColumn('boards.version', '>', 'current.version');
                        });
                });
            })
            ->select('boards.updated_at')
            ->get();

        $lagSeconds = $snapshotRows
            ->map(static fn (object $row): int => max(0, $now->getTimestamp() - CarbonImmutable::parse($row->updated_at)->getTimestamp()))
            ->all();
        $staleLags = array_values(array_filter($lagSeconds, static fn (int $lag): bool => $lag > 30));

        $whiteboardJobs = DB::table('jobs')->where(function ($query): void {
            $query->where('payload', 'like', '%DiscoverDirtyWhiteboards%')
                ->orWhere('payload', 'like', '%CompactWhiteboard%')
                ->orWhere('payload', 'like', '%PruneWhiteboardHistory%');
        });
        $pendingJobs = (clone $whiteboardJobs)->count();
        $oldestPendingAt = (clone $whiteboardJobs)->min('created_at');
        $oldestPendingSeconds = $oldestPendingAt === null
            ? 0
            : max(0, $now->getTimestamp() - (int) $oldestPendingAt);

        $failedJobs = DB::table('failed_jobs')
            ->where(function ($query): void {
                $query->where('payload', 'like', '%DiscoverDirtyWhiteboards%')
                    ->orWhere('payload', 'like', '%CompactWhiteboard%')
                    ->orWhere('payload', 'like', '%PruneWhiteboardHistory%');
            })
            ->count();

        $metrics = [
            'stale_boards' => count($staleLags),
            'max_snapshot_lag_seconds' => $staleLags === [] ? 0 : max($staleLags),
            'pending_jobs' => $pendingJobs,
            'oldest_pending_seconds' => $oldestPendingSeconds,
            'failed_jobs' => $failedJobs,
            'warning' => $staleLags !== [] || ($pendingJobs > 0 && $oldestPendingSeconds > 30) || $failedJobs > 0,
        ];

        if ($metrics['warning']) {
            Log::warning('Pizarrones con snapshot atrasado o Jobs pendientes/fallidos.', $metrics);
        }

        return $metrics;
    }
}
