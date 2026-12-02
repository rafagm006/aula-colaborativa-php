<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\LeaseBusyException;
use App\WhiteboardStrokes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as LaravelValidator;

class WhiteboardStrokeController extends Controller
{
    private const MAX_PAYLOAD_BYTES = 65_536;

    public function __construct(private WhiteboardStrokes $strokes) {}

    public function store(Request $request, int $whiteboard): JsonResponse
    {
        if (strlen($request->getContent()) > self::MAX_PAYLOAD_BYTES) {
            return response()->json(['message' => 'El trazo excede el límite de 64 KiB.'], 413);
        }

        $validator = Validator::make($request->all(), [
            'client_stroke_id' => ['required', 'uuid'],
            'lease_token' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
            'generation' => ['required', 'integer', 'min:1'],
            'points' => ['required', 'array', 'min:1', 'max:1000'],
            'points.*' => ['required', 'array:x,y'],
            'points.*.x' => ['required', 'numeric', 'min:0', 'max:1'],
            'points.*.y' => ['required', 'numeric', 'min:0', 'max:1'],
        ]);
        $unknownKeys = array_diff(array_keys($request->all()), ['client_stroke_id', 'lease_token', 'generation', 'points']);
        $validator->after(function (LaravelValidator $validator) use ($unknownKeys): void {
            if ($unknownKeys !== []) {
                $validator->errors()->add('request', 'El payload contiene campos no permitidos.');
            }
        });
        $data = $validator->validate();

        try {
            $result = $this->strokes->append($request->user()->id, $whiteboard, $data);
        } catch (LeaseBusyException) {
            return response()->json(['message' => 'Servicio ocupado; intenta de nuevo.'], 503)->header('Retry-After', '1');
        }

        return match ($result['state']) {
            'created' => response()->json(['data' => $result['stroke']], 201)->header('Cache-Control', 'no-store'),
            'replayed' => response()->json(['data' => $result['stroke'], 'replayed' => true])->header('Cache-Control', 'no-store'),
            'idempotency_conflict' => response()->json([
                'code' => 'IDEMPOTENCY_CONFLICT',
                'message' => 'El identificador ya se usó con otro contenido.',
            ], 409),
            'closed' => response()->json(['message' => 'La sesión está cerrada.'], 410),
            'not_present' => response()->json(['message' => 'Debes estar en la sesión para escribir.'], 409),
            'not_found' => response()->json(['message' => 'Pizarrón no disponible.'], 404),
            default => response()->json(['message' => 'El turno venció o cambió de propietario.'], 409),
        };
    }

    public function changes(Request $request, int $whiteboard): JsonResponse
    {
        $data = $request->validate([
            'after_version' => ['required', 'integer', 'min:0'],
        ]);
        $result = $this->strokes->changes($request->user()->id, $whiteboard, (int) $data['after_version']);

        return match ($result['state']) {
            'ready' => response()->json(['data' => array_filter([
                'current_version' => $result['current_version'],
                'changes' => $result['changes'],
                'has_more' => $result['has_more'],
                'snapshot' => $result['snapshot'] ?? null,
            ], static fn (mixed $value): bool => $value !== null)])->header('Cache-Control', 'no-store'),
            'resync_required' => response()->json([
                'code' => 'RESYNC_REQUIRED',
                'message' => 'El historial no permite continuar desde esa versión; se requiere resincronizar.',
            ], 409),
            'closed' => response()->json(['message' => 'La sesión está cerrada.'], 410),
            'not_present' => response()->json(['message' => 'Debes estar en la sesión para consultar cambios.'], 409),
            default => response()->json(['message' => 'Pizarrón no disponible.'], 404),
        };
    }

    public function clear(Request $request, int $whiteboard): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'client_clear_id' => ['required', 'uuid'],
            'confirmation' => ['required', 'in:CLEAR'],
        ]);
        $unknownKeys = array_diff(array_keys($request->all()), ['client_clear_id', 'confirmation']);
        $validator->after(function (LaravelValidator $validator) use ($unknownKeys): void {
            if ($unknownKeys !== []) {
                $validator->errors()->add('request', 'El payload contiene campos no permitidos.');
            }
        });
        $data = $validator->validate();

        try {
            $result = $this->strokes->clear($request->user()->id, $whiteboard, $data['client_clear_id']);
        } catch (LeaseBusyException) {
            return response()->json(['message' => 'Servicio ocupado; intenta de nuevo.'], 503)->header('Retry-After', '1');
        }

        return match ($result['state']) {
            'created' => response()->json(['data' => $result['operation']], 201)->header('Cache-Control', 'no-store'),
            'replayed' => response()->json(['data' => $result['operation'], 'replayed' => true])->header('Cache-Control', 'no-store'),
            'closed' => response()->json(['message' => 'La sesión está cerrada.'], 410),
            'not_present' => response()->json(['message' => 'Debes estar en la sesión para limpiar.'], 409),
            'forbidden' => response()->json(['message' => 'Solo el instructor puede limpiar el pizarrón.'], 403),
            default => response()->json(['message' => 'Pizarrón no disponible.'], 404),
        };
    }
}
