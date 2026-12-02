<?php

namespace App\Http\Controllers\Api;

use App\ClassroomRole;
use App\Http\Controllers\Controller;
use App\WhiteboardLease;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class ClassroomSessionController extends Controller
{
    public function __construct(private WhiteboardLease $leases) {}

    public function open(Request $request, int $classroom): JsonResponse
    {
        $result = DB::transaction(function () use ($request, $classroom): array {
            $room = DB::table('classrooms')->where('id', $classroom)->lockForUpdate()->first();
            if (! $room) {
                return ['state' => 'not_found'];
            }

            $active = DB::table('classroom_sessions')
                ->where('classroom_id', $classroom)
                ->where('status', 'open')
                ->where('active_slot', 1)
                ->lockForUpdate()
                ->first();

            $membership = DB::table('classroom_memberships')
                ->where('classroom_id', $classroom)
                ->where('user_id', $request->user()->id)
                ->lockForUpdate()
                ->first();
            if (! $membership) {
                return ['state' => 'not_found'];
            }

            if ($membership->role !== ClassroomRole::Instructor->value) {
                return ['state' => 'forbidden'];
            }

            if ($active) {
                return ['state' => 'already_open'];
            }

            $openedAt = now();
            $sessionId = DB::table('classroom_sessions')->insertGetId([
                'classroom_id' => $classroom,
                'status' => 'open',
                'active_slot' => 1,
                'opened_at' => $openedAt,
                'closed_at' => null,
                'created_at' => $openedAt,
                'updated_at' => $openedAt,
            ]);
            $whiteboardId = DB::table('whiteboards')->insertGetId([
                'classroom_session_id' => $sessionId,
                'created_at' => $openedAt,
                'updated_at' => $openedAt,
            ]);
            DB::table('session_participations')->insert([
                'classroom_session_id' => $sessionId,
                'user_id' => $request->user()->id,
                'joined_at' => $openedAt,
                'left_at' => null,
                'created_at' => $openedAt,
                'updated_at' => $openedAt,
            ]);

            return [
                'state' => 'created',
                'session' => DB::table('classroom_sessions')->where('id', $sessionId)->first(),
                'whiteboard_id' => $whiteboardId,
            ];
        }, attempts: 3);

        if ($result['state'] === 'not_found') {
            return response()->json(['message' => 'Sala no disponible.'], 404);
        }

        if ($result['state'] === 'forbidden') {
            return response()->json(['message' => 'Solo el instructor puede abrir la sesión.'], 403);
        }

        if ($result['state'] === 'already_open') {
            return response()->json(['message' => 'La sala ya tiene una sesión abierta.'], 409);
        }

        return response()->json([
            'data' => $this->sessionData($result['session'], (int) $result['whiteboard_id']),
        ], 201)->header('Cache-Control', 'no-store');
    }

    public function close(Request $request, int $sessionId): JsonResponse
    {
        $result = DB::transaction(function () use ($request, $sessionId): array {
            $classroomId = DB::table('classroom_sessions')->where('id', $sessionId)->value('classroom_id');
            if ($classroomId === null) {
                return ['state' => 'not_found'];
            }

            $room = DB::table('classrooms')->where('id', $classroomId)->lockForUpdate()->first();
            $session = DB::table('classroom_sessions')
                ->where('id', $sessionId)
                ->where('classroom_id', $classroomId)
                ->lockForUpdate()
                ->first();
            if (! $room || ! $session) {
                return ['state' => 'not_found'];
            }

            $membership = DB::table('classroom_memberships')
                ->where('classroom_id', $classroomId)
                ->where('user_id', $request->user()->id)
                ->lockForUpdate()
                ->first();

            if (! $membership) {
                return ['state' => 'not_found'];
            }

            if ($membership->role !== ClassroomRole::Instructor->value) {
                return ['state' => 'forbidden'];
            }

            if ($session->status === 'closed') {
                return ['state' => 'closed', 'session' => $session];
            }

            $closedAt = now();
            DB::table('classroom_sessions')->where('id', $sessionId)->update([
                'status' => 'closed',
                'active_slot' => null,
                'closed_at' => $closedAt,
                'updated_at' => $closedAt,
            ]);
            DB::table('session_participations')
                ->where('classroom_session_id', $sessionId)
                ->whereNull('left_at')
                ->update(['left_at' => $closedAt, 'updated_at' => $closedAt]);
            $this->leases->closeSession($sessionId);

            return [
                'state' => 'closed',
                'session' => DB::table('classroom_sessions')->where('id', $sessionId)->first(),
            ];
        }, attempts: 3);

        if ($result['state'] === 'not_found') {
            return response()->json(['message' => 'Sesión no disponible.'], 404);
        }

        if ($result['state'] === 'forbidden') {
            return response()->json(['message' => 'Solo el instructor puede cerrar la sesión.'], 403);
        }

        return response()->json([
            'data' => $this->sessionData($result['session']),
        ])->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, int $sessionId): JsonResponse
    {
        $session = DB::table('classroom_sessions')
            ->join('classroom_memberships', 'classroom_memberships.classroom_id', '=', 'classroom_sessions.classroom_id')
            ->where('classroom_sessions.id', $sessionId)
            ->where('classroom_memberships.user_id', $request->user()->id)
            ->select('classroom_sessions.*')
            ->first();

        abort_unless($session, 404);

        $participants = [];
        if ($session->status === 'open') {
            $participants = DB::table('session_participations')
                ->join('users', 'users.id', '=', 'session_participations.user_id')
                ->join('classroom_memberships', function ($join) use ($session): void {
                    $join->on('classroom_memberships.user_id', '=', 'session_participations.user_id')
                        ->where('classroom_memberships.classroom_id', '=', $session->classroom_id);
                })
                ->where('session_participations.classroom_session_id', $sessionId)
                ->whereNull('session_participations.left_at')
                ->select('users.id', 'users.name', 'classroom_memberships.role', 'session_participations.joined_at')
                ->orderBy('users.name')
                ->get();
        }

        $whiteboardId = DB::table('whiteboards')->where('classroom_session_id', $sessionId)->value('id');

        return response()->json([
            'data' => $this->sessionData($session, $whiteboardId === null ? null : (int) $whiteboardId) + [
                'participants' => $participants,
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function join(Request $request, int $sessionId): JsonResponse
    {
        $result = DB::transaction(function () use ($request, $sessionId): array {
            $classroomId = DB::table('classroom_sessions')->where('id', $sessionId)->value('classroom_id');
            if ($classroomId === null) {
                return ['state' => 'not_found'];
            }

            $room = DB::table('classrooms')->where('id', $classroomId)->lockForUpdate()->first();
            $session = DB::table('classroom_sessions')
                ->where('id', $sessionId)
                ->where('classroom_id', $classroomId)
                ->lockForUpdate()
                ->first();
            if (! $room || ! $session) {
                return ['state' => 'not_found'];
            }

            $membership = DB::table('classroom_memberships')
                ->where('classroom_id', $classroomId)
                ->where('user_id', $request->user()->id)
                ->lockForUpdate()
                ->first();

            if (! $membership) {
                return ['state' => 'not_found'];
            }

            if ($session->status !== 'open' || (int) $session->active_slot !== 1) {
                return ['state' => 'closed'];
            }

            $participation = DB::table('session_participations')
                ->where('classroom_session_id', $sessionId)
                ->where('user_id', $request->user()->id)
                ->lockForUpdate()
                ->first();
            $joinedAt = now();

            if ($participation && $participation->left_at === null) {
                return ['state' => 'joined', 'participation' => $participation];
            }

            if ($participation) {
                DB::table('session_participations')->where('id', $participation->id)->update([
                    'joined_at' => $joinedAt,
                    'left_at' => null,
                    'updated_at' => $joinedAt,
                ]);
                $participationId = $participation->id;
            } else {
                $participationId = DB::table('session_participations')->insertGetId([
                    'classroom_session_id' => $sessionId,
                    'user_id' => $request->user()->id,
                    'joined_at' => $joinedAt,
                    'left_at' => null,
                    'created_at' => $joinedAt,
                    'updated_at' => $joinedAt,
                ]);
            }

            return [
                'state' => 'joined',
                'participation' => DB::table('session_participations')->where('id', $participationId)->first(),
            ];
        }, attempts: 3);

        if ($result['state'] === 'not_found') {
            return response()->json(['message' => 'Sesión no disponible.'], 404);
        }

        if ($result['state'] === 'closed') {
            return response()->json(['message' => 'La sesión está cerrada.'], 410);
        }

        return response()->json(['data' => $result['participation']])->header('Cache-Control', 'no-store');
    }

    public function leave(Request $request, int $sessionId): Response
    {
        DB::transaction(function () use ($request, $sessionId): void {
            $classroomId = DB::table('classroom_sessions')->where('id', $sessionId)->value('classroom_id');
            abort_unless($classroomId !== null, 404);

            $room = DB::table('classrooms')->where('id', $classroomId)->lockForUpdate()->first();
            $session = DB::table('classroom_sessions')
                ->where('id', $sessionId)
                ->where('classroom_id', $classroomId)
                ->lockForUpdate()
                ->first();
            abort_unless($room && $session, 404);

            $membership = DB::table('classroom_memberships')
                ->where('classroom_id', $classroomId)
                ->where('user_id', $request->user()->id)
                ->lockForUpdate()
                ->first();
            abort_unless($membership, 404);

            $leftAt = now();
            DB::table('session_participations')
                ->where('classroom_session_id', $sessionId)
                ->where('user_id', $request->user()->id)
                ->whereNull('left_at')
                ->update(['left_at' => $leftAt, 'updated_at' => $leftAt]);
            $this->leases->withdrawFromSession($request->user()->id, $sessionId);
        }, attempts: 3);

        return response()->noContent();
    }

    /** @return array{id: int, classroom_id: int, status: string, opened_at: mixed, closed_at: mixed, whiteboard_id?: int|null} */
    private function sessionData(object $session, ?int $whiteboardId = null): array
    {
        $data = [
            'id' => (int) $session->id,
            'classroom_id' => (int) $session->classroom_id,
            'status' => (string) $session->status,
            'opened_at' => $session->opened_at,
            'closed_at' => $session->closed_at,
        ];

        if ($whiteboardId !== null) {
            $data['whiteboard_id'] = $whiteboardId;
        }

        return $data;
    }
}
