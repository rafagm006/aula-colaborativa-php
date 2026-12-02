<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;

Broadcast::channel('board.{whiteboardId}', function (User $user, string $whiteboardId): bool {
    return DB::table('whiteboards')
        ->join('classroom_sessions', 'classroom_sessions.id', '=', 'whiteboards.classroom_session_id')
        ->join('classroom_memberships', 'classroom_memberships.classroom_id', '=', 'classroom_sessions.classroom_id')
        ->join('session_participations', function ($join) use ($user): void {
            $join->on('session_participations.classroom_session_id', '=', 'classroom_sessions.id')
                ->where('session_participations.user_id', '=', $user->id)
                ->whereNull('session_participations.left_at');
        })
        ->where('whiteboards.id', $whiteboardId)
        ->where('classroom_memberships.user_id', $user->id)
        ->where('classroom_sessions.status', 'open')
        ->where('classroom_sessions.active_slot', 1)
        ->exists();
});
