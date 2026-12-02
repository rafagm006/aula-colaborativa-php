<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClassroomController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rooms = DB::table('classrooms')
            ->join('classroom_memberships', 'classrooms.id', '=', 'classroom_memberships.classroom_id')
            ->leftJoin('classroom_sessions as active_sessions', function (JoinClause $join): void {
                $join->on('active_sessions.classroom_id', '=', 'classrooms.id')
                    ->where('active_sessions.status', '=', 'open')
                    ->where('active_sessions.active_slot', '=', 1);
            })
            ->where('classroom_memberships.user_id', $request->user()->id)
            ->select(
                'classrooms.id',
                'classrooms.name',
                'classroom_memberships.role',
                'active_sessions.id as active_session_id',
                'active_sessions.opened_at as session_opened_at',
            )
            ->orderBy('classrooms.name')
            ->get();

        return response()->json(['data' => $rooms])->header('Cache-Control', 'no-store');
    }

    public function sessions(Request $request, int $classroom): JsonResponse
    {
        abort_unless(
            DB::table('classroom_memberships')
                ->where('classroom_id', $classroom)
                ->where('user_id', $request->user()->id)
                ->exists(),
            404,
        );

        $activeParticipantCount = DB::table('session_participations')
            ->selectRaw('COUNT(*)')
            ->whereColumn('session_participations.classroom_session_id', 'classroom_sessions.id')
            ->whereNull('session_participations.left_at');

        $sessions = DB::table('classroom_sessions')
            ->where('classroom_id', $classroom)
            ->where('status', 'open')
            ->where('active_slot', 1)
            ->select('id', 'classroom_id', 'status', 'opened_at')
            ->addSelect(['participant_count' => $activeParticipantCount])
            ->get();

        return response()->json(['data' => $sessions])->header('Cache-Control', 'no-store');
    }
}
