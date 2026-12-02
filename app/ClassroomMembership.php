<?php

namespace App;

use Illuminate\Support\Facades\DB;

/** A membership lookup only; this is not an authorization policy. */
class ClassroomMembership
{
    public function includesUserInSession(int $userId, int $sessionId): bool
    {
        return DB::table('classroom_sessions')
            ->join('classroom_memberships', 'classroom_memberships.classroom_id', '=', 'classroom_sessions.classroom_id')
            ->where('classroom_sessions.id', $sessionId)
            ->where('classroom_memberships.user_id', $userId)
            ->exists();
    }

    public function hasRoleInSession(int $userId, int $sessionId, ClassroomRole $role): bool
    {
        return DB::table('classroom_sessions')
            ->join('classroom_memberships', 'classroom_memberships.classroom_id', '=', 'classroom_sessions.classroom_id')
            ->where('classroom_sessions.id', $sessionId)
            ->where('classroom_memberships.user_id', $userId)
            ->where('classroom_memberships.role', $role->value)
            ->exists();
    }
}
