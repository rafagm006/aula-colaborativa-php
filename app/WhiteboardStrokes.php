<?php

namespace App;

use App\Events\WhiteboardCleared;
use App\Events\WhiteboardStrokeCommitted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PDOException;
use Throwable;

class WhiteboardStrokes
{
    /** @param array{client_stroke_id: string, lease_token: string, generation: int, points: array<int, array{x: float|int, y: float|int}>} $input
     * @return array{state: string, stroke?: array<string, mixed>}
     */
    public function append(int $userId, int $whiteboardId, array $input): array
    {
        try {
            return DB::transaction(function () use ($userId, $whiteboardId, $input): array {
                $identity = DB::table('whiteboards')
                    ->join('classroom_sessions', 'classroom_sessions.id', '=', 'whiteboards.classroom_session_id')
                    ->where('whiteboards.id', $whiteboardId)
                    ->select('classroom_sessions.id as session_id', 'classroom_sessions.classroom_id')
                    ->first();

                if (! $identity) {
                    return ['state' => 'not_found'];
                }

                $room = DB::table('classrooms')->where('id', $identity->classroom_id)->lockForUpdate()->first();
                if (! $room) {
                    return ['state' => 'not_found'];
                }

                $session = DB::table('classroom_sessions')
                    ->where('id', $identity->session_id)
                    ->where('classroom_id', $identity->classroom_id)
                    ->lockForUpdate()
                    ->first();

                if (! $session) {
                    return ['state' => 'not_found'];
                }

                if ($session->status !== 'open' || (int) $session->active_slot !== 1) {
                    return ['state' => 'closed'];
                }

                $membership = DB::table('classroom_memberships')
                    ->where('classroom_id', $session->classroom_id)
                    ->where('user_id', $userId)
                    ->lockForUpdate()
                    ->first();

                if (! $membership) {
                    return ['state' => 'not_found'];
                }

                $participation = DB::table('session_participations')
                    ->where('classroom_session_id', $session->id)
                    ->where('user_id', $userId)
                    ->whereNull('left_at')
                    ->lockForUpdate()
                    ->first();

                if (! $participation) {
                    return ['state' => 'not_present'];
                }

                $lease = DB::table('whiteboard_leases')
                    ->where('whiteboard_id', $whiteboardId)
                    ->lockForUpdate()
                    ->first();
                $now = now()->timestamp;

                if (! $lease
                    || (int) $lease->user_id !== $userId
                    || (int) $lease->generation !== (int) $input['generation']
                    || (int) $lease->expires_at <= $now
                    || ! hash_equals((string) $lease->token_hash, hash('sha256', $input['lease_token']))) {
                    return ['state' => 'lease_conflict'];
                }

                $board = DB::table('whiteboards')
                    ->where('id', $whiteboardId)
                    ->where('classroom_session_id', $session->id)
                    ->lockForUpdate()
                    ->first();

                if (! $board) {
                    return ['state' => 'not_found'];
                }

                $points = array_map(
                    static fn (array $point): array => ['x' => (float) $point['x'], 'y' => (float) $point['y']],
                    $input['points'],
                );
                $encodedPoints = json_encode($points, JSON_THROW_ON_ERROR);
                $payloadHash = hash('sha256', $encodedPoints);

                $existing = DB::table('whiteboard_strokes')
                    ->where('whiteboard_id', $whiteboardId)
                    ->where('user_id', $userId)
                    ->where('client_stroke_id', $input['client_stroke_id'])
                    ->first();

                if ($existing) {
                    $samePayload = is_string($existing->payload_hash)
                        ? hash_equals($existing->payload_hash, $payloadHash)
                        : ($existing->points !== null
                            && json_encode(json_decode($existing->points, true, flags: JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR) === $encodedPoints);
                    if (! $samePayload) {
                        return ['state' => 'idempotency_conflict'];
                    }

                    return ['state' => 'replayed', 'stroke' => $this->serializeStroke($existing)];
                }

                $version = (int) $board->version + 1;
                $createdAt = now();
                $createdAtIso = Carbon::parse($createdAt->format('Y-m-d H:i:s'))->toISOString();
                $stroke = [
                    'type' => 'stroke',
                    'client_stroke_id' => $input['client_stroke_id'],
                    'client_clear_id' => null,
                    'version' => $version,
                    'points' => $points,
                    'created_at' => $createdAtIso,
                ];

                DB::table('whiteboard_strokes')->insert([
                    'whiteboard_id' => $whiteboardId,
                    'user_id' => $userId,
                    'operation_type' => 'stroke',
                    'client_stroke_id' => $input['client_stroke_id'],
                    'version' => $version,
                    'points' => $encodedPoints,
                    'payload_hash' => $payloadHash,
                    'created_at' => $createdAt,
                ]);
                DB::table('whiteboards')->where('id', $whiteboardId)->update([
                    'version' => $version,
                    'updated_at' => $createdAt,
                ]);

                WhiteboardStrokeCommitted::dispatch(
                    $whiteboardId,
                    $version,
                    $stroke['client_stroke_id'],
                    $stroke['points'],
                );

                return ['state' => 'created', 'stroke' => $stroke];
            }, attempts: 3);
        } catch (Throwable $exception) {
            if ($this->isMysqlContention($exception)) {
                throw new LeaseBusyException('MySQL ocupado; reintentos agotados.', 0, $exception);
            }

            throw $exception;
        }
    }

    /** @return array{state: string, operation?: array<string, mixed>} */
    public function clear(int $userId, int $whiteboardId, string $clientClearId): array
    {
        try {
            return DB::transaction(function () use ($userId, $whiteboardId, $clientClearId): array {
                $identity = DB::table('whiteboards')
                    ->join('classroom_sessions', 'classroom_sessions.id', '=', 'whiteboards.classroom_session_id')
                    ->where('whiteboards.id', $whiteboardId)
                    ->select('classroom_sessions.id as session_id', 'classroom_sessions.classroom_id')
                    ->first();

                if (! $identity) {
                    return ['state' => 'not_found'];
                }

                $room = DB::table('classrooms')->where('id', $identity->classroom_id)->lockForUpdate()->first();
                if (! $room) {
                    return ['state' => 'not_found'];
                }

                $session = DB::table('classroom_sessions')
                    ->where('id', $identity->session_id)
                    ->where('classroom_id', $identity->classroom_id)
                    ->lockForUpdate()
                    ->first();

                if (! $session) {
                    return ['state' => 'not_found'];
                }
                if ($session->status !== 'open' || (int) $session->active_slot !== 1) {
                    return ['state' => 'closed'];
                }

                $membership = DB::table('classroom_memberships')
                    ->where('classroom_id', $session->classroom_id)
                    ->where('user_id', $userId)
                    ->lockForUpdate()
                    ->first();
                if (! $membership) {
                    return ['state' => 'not_found'];
                }
                if ($membership->role !== ClassroomRole::Instructor->value) {
                    return ['state' => 'forbidden'];
                }

                $participation = DB::table('session_participations')
                    ->where('classroom_session_id', $session->id)
                    ->where('user_id', $userId)
                    ->whereNull('left_at')
                    ->lockForUpdate()
                    ->first();
                if (! $participation) {
                    return ['state' => 'not_present'];
                }

                $board = DB::table('whiteboards')
                    ->where('id', $whiteboardId)
                    ->where('classroom_session_id', $session->id)
                    ->lockForUpdate()
                    ->first();
                if (! $board) {
                    return ['state' => 'not_found'];
                }

                $existing = DB::table('whiteboard_strokes')
                    ->where('whiteboard_id', $whiteboardId)
                    ->where('user_id', $userId)
                    ->where('client_clear_id', $clientClearId)
                    ->first();
                if ($existing) {
                    return ['state' => 'replayed', 'operation' => $this->serializeStroke($existing)];
                }

                $createdAt = now();
                $operation = [
                    'type' => 'clear',
                    'client_clear_id' => $clientClearId,
                    'version' => (int) $board->version + 1,
                    'points' => [],
                    'created_at' => Carbon::parse($createdAt->format('Y-m-d H:i:s'))->toISOString(),
                ];

                DB::table('whiteboard_strokes')->insert([
                    'whiteboard_id' => $whiteboardId,
                    'user_id' => $userId,
                    'operation_type' => 'clear',
                    'client_clear_id' => $clientClearId,
                    'version' => $operation['version'],
                    'points' => null,
                    'created_at' => $createdAt,
                ]);
                DB::table('whiteboards')->where('id', $whiteboardId)->update([
                    'version' => $operation['version'],
                    'updated_at' => $createdAt,
                ]);

                WhiteboardCleared::dispatch($whiteboardId, $operation['version']);

                return ['state' => 'created', 'operation' => $operation];
            }, attempts: 3);
        } catch (Throwable $exception) {
            if ($this->isMysqlContention($exception)) {
                throw new LeaseBusyException('MySQL ocupado; reintentos agotados.', 0, $exception);
            }

            throw $exception;
        }
    }

    /** @return array{state: string, current_version?: int, has_more?: bool, changes?: array<int, array<string, mixed>>, snapshot?: array{version: int, last_clear_version: int|null, strokes: array<int, array<string, mixed>>}} */
    public function changes(int $userId, int $whiteboardId, int $afterVersion): array
    {
        $context = DB::table('whiteboards')
            ->join('classroom_sessions', 'classroom_sessions.id', '=', 'whiteboards.classroom_session_id')
            ->join('classroom_memberships', function ($join) use ($userId): void {
                $join->on('classroom_memberships.classroom_id', '=', 'classroom_sessions.classroom_id')
                    ->where('classroom_memberships.user_id', '=', $userId);
            })
            ->where('whiteboards.id', $whiteboardId)
            ->select('whiteboards.version', 'classroom_sessions.id as session_id', 'classroom_sessions.status', 'classroom_sessions.active_slot')
            ->first();

        if (! $context) {
            return ['state' => 'not_found'];
        }

        if ($context->status !== 'open' || (int) $context->active_slot !== 1) {
            return ['state' => 'closed'];
        }

        $present = DB::table('session_participations')
            ->where('classroom_session_id', $context->session_id)
            ->where('user_id', $userId)
            ->whereNull('left_at')
            ->exists();

        if (! $present) {
            return ['state' => 'not_present'];
        }

        $currentVersion = (int) $context->version;
        if ($afterVersion > $currentVersion) {
            return ['state' => 'resync_required'];
        }

        $lastClear = DB::table('whiteboard_strokes')
            ->where('whiteboard_id', $whiteboardId)
            ->where('operation_type', 'clear')
            ->where('version', '<=', $currentVersion)
            ->orderByDesc('version')
            ->first();
        $snapshotPayload = null;
        $snapshot = DB::table('whiteboard_snapshots')
            ->where('whiteboard_id', $whiteboardId)
            ->where('slot', 'current')
            ->first();
        $snapshotVersion = (int) ($snapshot->version ?? 0);
        if ($snapshot && $snapshotVersion > $afterVersion && $snapshotVersion <= $currentVersion) {
            $content = is_string($snapshot->content)
                ? json_decode($snapshot->content, true, flags: JSON_THROW_ON_ERROR)
                : $snapshot->content;
            if (is_array($content)
                && array_key_exists('last_clear_version', $content)
                && isset($content['strokes'])
                && is_array($content['strokes'])
                && (! $lastClear || (int) $lastClear->version <= $snapshotVersion)) {
                $visibleStrokes = [];
                $snapshotIsValid = true;
                foreach ($content['strokes'] as $stroke) {
                    if (! is_array($stroke)
                        || ! isset($stroke['client_stroke_id'], $stroke['version'])
                        || ! is_array($stroke['points'] ?? null)
                        || (int) $stroke['version'] > $snapshotVersion) {
                        $snapshotIsValid = false;
                        break;
                    }

                    foreach ($stroke['points'] as $point) {
                        if (! is_array($point)
                            || ! isset($point['x'], $point['y'])
                            || ! is_numeric($point['x'])
                            || ! is_numeric($point['y'])) {
                            $snapshotIsValid = false;
                            break 2;
                        }
                    }

                    if (! is_string($stroke['client_stroke_id']) || ! is_numeric($stroke['version'])) {
                        $snapshotIsValid = false;
                        break;
                    }

                    $visibleStrokes[] = [
                        'client_stroke_id' => $stroke['client_stroke_id'],
                        'version' => (int) $stroke['version'],
                        'points' => $stroke['points'],
                    ];
                }
                $snapshotClearVersion = $content['last_clear_version'] === null
                    ? null
                    : (is_numeric($content['last_clear_version']) ? (int) $content['last_clear_version'] : false);
                if ($snapshotClearVersion === false
                    || ($snapshotClearVersion !== null && $snapshotClearVersion > $snapshotVersion)
                    || $snapshotClearVersion !== ($lastClear ? (int) $lastClear->version : null)) {
                    $snapshotIsValid = false;
                }

                if ($snapshotIsValid) {
                    $snapshotPayload = [
                        'version' => $snapshotVersion,
                        'last_clear_version' => $snapshotClearVersion,
                        'strokes' => $visibleStrokes,
                    ];
                }
            }
        }

        $includeClearMarker = ! $snapshotPayload && $lastClear && $afterVersion < (int) $lastClear->version;
        $cursorVersion = $snapshotPayload
            ? $snapshotPayload['version']
            : ($includeClearMarker ? (int) $lastClear->version : $afterVersion);
        $clearMarker = $includeClearMarker ? $this->serializeStroke($lastClear) : null;
        $pageSize = 200 - (int) $includeClearMarker;
        $rows = DB::table('whiteboard_strokes')
            ->where('whiteboard_id', $whiteboardId)
            ->where('version', '>', $cursorVersion)
            ->where('version', '<=', $currentVersion)
            ->orderBy('version')
            ->limit($pageSize + 1)
            ->get();
        $hasMore = $rows->count() > $pageSize;
        $page = $clearMarker === null ? [] : [$clearMarker];
        $page = array_merge(
            $page,
            $rows->take($pageSize)->map(fn (object $stroke): array => $this->serializeStroke($stroke))->values()->all(),
        );
        $expectedVersion = $cursorVersion + 1;
        foreach (array_slice($page, (int) $includeClearMarker) as $stroke) {
            if ($stroke['version'] !== $expectedVersion) {
                return ['state' => 'resync_required'];
            }

            $expectedVersion++;
        }

        $lastCoveredVersion = $page === [] ? $cursorVersion : $page[array_key_last($page)]['version'];
        if ($page === [] && $cursorVersion < $currentVersion) {
            return ['state' => 'resync_required'];
        }
        if (! $hasMore && $lastCoveredVersion !== $currentVersion) {
            return ['state' => 'resync_required'];
        }

        $result = [
            'state' => 'ready',
            'current_version' => $currentVersion,
            'has_more' => $hasMore,
            'changes' => $page,
        ];
        if ($snapshotPayload !== null) {
            $result['snapshot'] = $snapshotPayload;
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function serializeStroke(object $stroke): array
    {
        return [
            'type' => (string) $stroke->operation_type,
            'client_stroke_id' => $stroke->client_stroke_id === null ? null : (string) $stroke->client_stroke_id,
            'client_clear_id' => $stroke->client_clear_id === null ? null : (string) $stroke->client_clear_id,
            'version' => (int) $stroke->version,
            'points' => $stroke->points === null ? [] : (is_string($stroke->points) ? json_decode($stroke->points, true, flags: JSON_THROW_ON_ERROR) : $stroke->points),
            'created_at' => Carbon::parse($stroke->created_at)->toISOString(),
        ];
    }

    private function isMysqlContention(Throwable $exception): bool
    {
        $cause = $exception;
        while ($cause !== null) {
            if ($cause instanceof PDOException) {
                $vendorCode = $cause->errorInfo[1] ?? null;
                if (in_array((int) $vendorCode, [1205, 1213], true) || $cause->getCode() === '40001') {
                    return true;
                }
            }

            $cause = $cause->getPrevious();
        }

        return false;
    }
}
