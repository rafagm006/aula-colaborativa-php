<?php

namespace App\Http\Controllers\Api;

use App\ClassroomMembership;
use App\Http\Controllers\Controller;
use App\LeaseBusyException;
use App\WhiteboardLease;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LeaseController extends Controller
{
    public function __construct(private WhiteboardLease $leases, private ClassroomMembership $memberships) {}

    public function status(Request $request, int $whiteboard): JsonResponse
    {
        $this->ensureMembership($request, $whiteboard);
        $result = $this->leases->status($request->user()->id, $whiteboard);

        return match ($result['state']) {
            'not_found' => response()->json(['message' => 'Pizarrón no disponible.'], 404),
            'closed' => response()->json(['message' => 'La sesión está cerrada.'], 410),
            default => response()->json(['data' => $result])->header('Cache-Control', 'no-store'),
        };
    }

    public function acquire(Request $request, int $whiteboard): JsonResponse
    {
        $this->ensureMembership($request, $whiteboard);
        try {
            return $this->acquisitionResponse($this->leases->acquire($request->user()->id, $whiteboard));
        } catch (LeaseBusyException) {
            return response()->json(['message' => 'Servicio ocupado; intenta de nuevo.'], 503)->header('Retry-After', '1');
        }
    }

    public function recover(Request $request, int $whiteboard): JsonResponse
    {
        $this->ensureMembership($request, $whiteboard);
        try {
            return $this->acquisitionResponse($this->leases->recover($request->user()->id, $whiteboard));
        } catch (LeaseBusyException) {
            return response()->json(['message' => 'Servicio ocupado; intenta de nuevo.'], 503)->header('Retry-After', '1');
        }
    }

    public function renew(Request $request, int $whiteboard): JsonResponse
    {
        $this->ensureMembership($request, $whiteboard);
        $data = $request->validate([
            'token' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'generation' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $result = $this->leases->renew($request->user()->id, $whiteboard, $data['token'], (int) $data['generation']);
        } catch (LeaseBusyException) {
            return response()->json(['message' => 'Servicio ocupado; intenta de nuevo.'], 503)->header('Retry-After', '1');
        }

        return match ($result['state']) {
            'renewed' => response()->json(['data' => ['renewed' => true, 'expires_at' => $result['expires_at']]])->header('Cache-Control', 'no-store'),
            'closed' => response()->json(['message' => 'La sesión está cerrada.'], 410),
            'not_present' => response()->json(['message' => 'Debes estar en la sesión para renovar el turno.'], 409),
            'not_found' => response()->json(['message' => 'Pizarrón no disponible.'], 404),
            default => response()->json(['renewed' => false, 'message' => 'El turno venció o cambió de propietario.'], 409),
        };
    }

    public function release(Request $request, int $whiteboard): JsonResponse
    {
        $this->ensureMembership($request, $whiteboard);
        $data = $request->validate([
            'token' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'generation' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $result = $this->leases->release($request->user()->id, $whiteboard, $data['token'], (int) $data['generation']);
        } catch (LeaseBusyException) {
            return response()->json(['message' => 'Servicio ocupado; intenta de nuevo.'], 503)->header('Retry-After', '1');
        }

        return match ($result['state']) {
            'released' => response()->json(['data' => ['released' => true]])->header('Cache-Control', 'no-store'),
            'closed' => response()->json(['message' => 'La sesión está cerrada.'], 410),
            'not_found' => response()->json(['message' => 'Pizarrón no disponible.'], 404),
            default => response()->json(['released' => false, 'message' => 'El turno venció o cambió de propietario.'], 409),
        };
    }

    /** @param array<string, mixed> $result */
    private function acquisitionResponse(array $result): JsonResponse
    {
        return match ($result['state']) {
            'granted' => response()->json(['data' => $result], $result['replayed'] ? 200 : 201)->header('Cache-Control', 'no-store'),
            'queued' => response()->json(['data' => ['queued' => true, 'position' => $result['queue_position']]], 202)->header('Cache-Control', 'no-store'),
            'closed' => response()->json(['message' => 'La sesión está cerrada.'], 410),
            'not_present' => response()->json(['message' => 'Debes estar en la sesión para solicitar el turno.'], 409),
            'forbidden' => response()->json(['message' => 'Solo el instructor puede recuperar el turno.'], 403),
            'not_found' => response()->json(['message' => 'Pizarrón no disponible.'], 404),
            default => response()->json(['message' => 'Turno no disponible.'], 409),
        };
    }

    private function ensureMembership(Request $request, int $whiteboard): void
    {
        $session = DB::table('whiteboards')->where('id', $whiteboard)->value('classroom_session_id');
        abort_unless($session !== null && $this->memberships->includesUserInSession($request->user()->id, (int) $session), 404);
    }
}
