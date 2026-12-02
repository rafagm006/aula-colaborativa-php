<?php

namespace App;

use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDOException;
use Throwable;

class WhiteboardLease
{
    private const TTL_SECONDS = 30;

    public function acquire(int $userId, int $whiteboardId): array
    {
        return $this->transaction(function () use ($userId, $whiteboardId): array {
            $context = $this->lockedContext($userId, $whiteboardId, requirePresence: true);
            if ($context['state'] !== 'ready') {
                return ['state' => $context['state']];
            }

            $now = now()->timestamp;
            $lease = $this->lockLease($whiteboardId);

            if ((int) $lease->expires_at > $now) {
                $activeToken = $this->decryptStoredToken($lease->token_ciphertext);
                if ((int) $lease->user_id === $userId && $activeToken !== null) {
                    return $this->grantedPayload($lease, $activeToken, replayed: true);
                }

                if ((int) $lease->user_id === $userId || $activeToken === null) {
                    $this->revokeLease($whiteboardId, $now);
                    $lease = $this->lockLease($whiteboardId);
                } else {
                    $this->enqueue($whiteboardId, $userId);

                    return ['state' => 'queued', 'queue_position' => $this->queuePosition($whiteboardId, $userId)];
                }
            }

            $this->enqueue($whiteboardId, $userId);

            return $this->grantNext($whiteboardId, $userId, $lease, $now);
        });
    }

    public function recover(int $instructorId, int $whiteboardId): array
    {
        return $this->transaction(function () use ($instructorId, $whiteboardId): array {
            $context = $this->lockedContext($instructorId, $whiteboardId, requirePresence: false, requiredRole: ClassroomRole::Instructor);
            if ($context['state'] !== 'ready') {
                return ['state' => $context['state']];
            }

            $now = now()->timestamp;
            $lease = $this->lockLease($whiteboardId);
            $activeToken = $this->decryptStoredToken($lease->token_ciphertext);
            if ((int) $lease->expires_at > $now && (int) $lease->user_id === $instructorId && $activeToken !== null) {
                return $this->grantedPayload($lease, $activeToken, replayed: true);
            }

            DB::table('whiteboard_lease_queue')->where('whiteboard_id', $whiteboardId)->where('user_id', $instructorId)->delete();

            return $this->grantTo($whiteboardId, $instructorId, $lease, $now, replayed: false);
        });
    }

    public function renew(int $userId, int $whiteboardId, string $token, int $generation): array
    {
        return $this->transaction(function () use ($userId, $whiteboardId, $token, $generation): array {
            $context = $this->lockedContext($userId, $whiteboardId, requirePresence: true);
            if ($context['state'] !== 'ready') {
                return ['state' => $context['state']];
            }

            $now = now()->timestamp;
            $updated = $this->leaseQuery($userId, $whiteboardId, $token, $generation, $now)
                ->update(['expires_at' => $now + self::TTL_SECONDS]);

            return $updated === 1
                ? ['state' => 'renewed', 'expires_at' => $now + self::TTL_SECONDS]
                : ['state' => 'conflict'];
        });
    }

    public function release(int $userId, int $whiteboardId, string $token, int $generation): array
    {
        return $this->transaction(function () use ($userId, $whiteboardId, $token, $generation): array {
            $context = $this->lockedContext($userId, $whiteboardId, requirePresence: false);
            if ($context['state'] !== 'ready') {
                return ['state' => $context['state']];
            }

            $now = now()->timestamp;
            $updated = $this->leaseQuery($userId, $whiteboardId, $token, $generation, $now)
                ->update([
                    'user_id' => null,
                    'token_hash' => null,
                    'token_ciphertext' => null,
                    'expires_at' => $now,
                ]);

            return ['state' => $updated === 1 ? 'released' : 'conflict'];
        });
    }

    /** @return array{state: string, owner?: array{id: int, name: string}, expires_at?: int|null, queue_position?: int|null} */
    public function status(int $userId, int $whiteboardId): array
    {
        $context = DB::table('whiteboards')
            ->join('classroom_sessions', 'classroom_sessions.id', '=', 'whiteboards.classroom_session_id')
            ->join('classroom_memberships', 'classroom_memberships.classroom_id', '=', 'classroom_sessions.classroom_id')
            ->where('whiteboards.id', $whiteboardId)
            ->where('classroom_memberships.user_id', $userId)
            ->select('classroom_sessions.id as session_id', 'classroom_sessions.status as session_status', 'classroom_sessions.active_slot')
            ->first();

        if (! $context) {
            return ['state' => 'not_found'];
        }
        if ($context->session_status !== 'open' || (int) $context->active_slot !== 1) {
            return ['state' => 'closed'];
        }

        $lease = DB::table('whiteboard_leases')->where('whiteboard_id', $whiteboardId)->first();
        $now = now()->timestamp;
        $owner = null;
        $expiresAt = null;
        if ($lease && (int) $lease->expires_at > $now && $lease->user_id !== null) {
            $owner = DB::table('users')
                ->join('classroom_memberships', 'classroom_memberships.user_id', '=', 'users.id')
                ->join('classroom_sessions', 'classroom_sessions.classroom_id', '=', 'classroom_memberships.classroom_id')
                ->join('whiteboards', 'whiteboards.classroom_session_id', '=', 'classroom_sessions.id')
                ->where('whiteboards.id', $whiteboardId)
                ->where('users.id', $lease->user_id)
                ->select('users.id', 'users.name')
                ->first();
            $expiresAt = (int) $lease->expires_at;
        }

        return [
            'state' => 'open',
            'owner' => $owner ? ['id' => (int) $owner->id, 'name' => (string) $owner->name] : null,
            'expires_at' => $expiresAt,
            'queue_position' => $this->queuePosition($whiteboardId, $userId),
        ];
    }

    public function withdrawFromSession(int $userId, int $sessionId): void
    {
        $whiteboardId = DB::table('whiteboards')->where('classroom_session_id', $sessionId)->value('id');
        if ($whiteboardId === null) {
            return;
        }

        $whiteboardId = (int) $whiteboardId;
        DB::table('whiteboard_lease_queue')->where('whiteboard_id', $whiteboardId)->where('user_id', $userId)->delete();
        $this->expireOwner($whiteboardId, $userId, now()->timestamp);
    }

    public function closeSession(int $sessionId): void
    {
        $whiteboardId = DB::table('whiteboards')->where('classroom_session_id', $sessionId)->value('id');
        if ($whiteboardId === null) {
            return;
        }

        $whiteboardId = (int) $whiteboardId;
        DB::table('whiteboard_lease_queue')->where('whiteboard_id', $whiteboardId)->delete();
        $this->revokeLease($whiteboardId, now()->timestamp);
    }

    /** @return array{state: string, board?: object, session?: object, membership?: object} */
    private function lockedContext(int $userId, int $whiteboardId, bool $requirePresence, ?ClassroomRole $requiredRole = null): array
    {
        // Read the parent IDs first, then lock in the shared order: classroom -> session.
        $identity = DB::table('whiteboards')
            ->join('classroom_sessions', 'classroom_sessions.id', '=', 'whiteboards.classroom_session_id')
            ->where('whiteboards.id', $whiteboardId)
            ->select('whiteboards.classroom_session_id as session_id', 'classroom_sessions.classroom_id')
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

        // Revalidate the board-to-session link after acquiring the parent locks.
        $board = DB::table('whiteboards')
            ->where('id', $whiteboardId)
            ->where('classroom_session_id', $session->id)
            ->first();
        if (! $board) {
            return ['state' => 'not_found'];
        }

        $membership = DB::table('classroom_memberships')
            ->where('classroom_id', $session->classroom_id)
            ->where('user_id', $userId)
            ->lockForUpdate()
            ->first();
        if (! $membership) {
            return ['state' => 'not_found'];
        }
        if ($requiredRole !== null && $membership->role !== $requiredRole->value) {
            return ['state' => 'forbidden'];
        }
        if ($session->status !== 'open' || (int) $session->active_slot !== 1) {
            return ['state' => 'closed'];
        }

        if ($requirePresence) {
            $participation = DB::table('session_participations')
                ->where('classroom_session_id', $session->id)
                ->where('user_id', $userId)
                ->whereNull('left_at')
                ->lockForUpdate()
                ->first();
            if (! $participation) {
                return ['state' => 'not_present'];
            }
        }

        return ['state' => 'ready', 'board' => $board, 'session' => $session, 'membership' => $membership];
    }

    private function lockLease(int $whiteboardId): object
    {
        DB::table('whiteboard_leases')->insertOrIgnore([
            'whiteboard_id' => $whiteboardId,
            'user_id' => null,
            'token_hash' => null,
            'token_ciphertext' => null,
            'generation' => 0,
            'expires_at' => 0,
        ]);

        return DB::table('whiteboard_leases')->where('whiteboard_id', $whiteboardId)->lockForUpdate()->first();
    }

    /** @return array{state: string, token: string, generation: int, expires_at: int, replayed: bool} */
    private function grantedPayload(object $lease, string $token, bool $replayed): array
    {
        return [
            'state' => 'granted',
            'token' => $token,
            'generation' => (int) $lease->generation,
            'expires_at' => (int) $lease->expires_at,
            'replayed' => $replayed,
        ];
    }

    private function decryptStoredToken(?string $ciphertext): ?string
    {
        if (! is_string($ciphertext)) {
            return null;
        }

        try {
            return Crypt::decryptString($ciphertext);
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * @return array{state: string, token: string, generation: int, expires_at: int, replayed: bool}
     */
    private function grantTo(int $whiteboardId, int $userId, object $lease, int $now, bool $replayed): array
    {
        $token = bin2hex(random_bytes(32));
        $generation = (int) $lease->generation + 1;
        $expiresAt = $now + self::TTL_SECONDS;

        DB::table('whiteboard_leases')->where('whiteboard_id', $whiteboardId)->update([
            'user_id' => $userId,
            'token_hash' => hash('sha256', $token),
            'token_ciphertext' => Crypt::encryptString($token),
            'generation' => $generation,
            'expires_at' => $expiresAt,
        ]);

        return ['state' => 'granted', 'token' => $token, 'generation' => $generation, 'expires_at' => $expiresAt, 'replayed' => $replayed];
    }

    /**
     * @return array{state: string, token: string, generation: int, expires_at: int, replayed: bool}|array{state: string, queue_position: int}
     */
    private function grantNext(int $whiteboardId, int $requestingUserId, object $lease, int $now): array
    {
        while (true) {
            $queued = DB::table('whiteboard_lease_queue')
                ->where('whiteboard_id', $whiteboardId)
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if (! $queued) {
                return ['state' => 'unavailable'];
            }

            $context = $this->lockedContext((int) $queued->user_id, $whiteboardId, requirePresence: true);
            if ($context['state'] !== 'ready') {
                DB::table('whiteboard_lease_queue')->where('id', $queued->id)->delete();

                continue;
            }

            DB::table('whiteboard_lease_queue')->where('id', $queued->id)->delete();
            $grant = $this->grantTo($whiteboardId, (int) $queued->user_id, $lease, $now, replayed: false);
            if ((int) $queued->user_id === $requestingUserId) {
                return $grant;
            }

            return ['state' => 'queued', 'queue_position' => $this->queuePosition($whiteboardId, $requestingUserId)];
        }
    }

    private function enqueue(int $whiteboardId, int $userId): void
    {
        DB::table('whiteboard_lease_queue')->insertOrIgnore([
            'whiteboard_id' => $whiteboardId,
            'user_id' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function queuePosition(int $whiteboardId, int $userId): ?int
    {
        $request = DB::table('whiteboard_lease_queue')
            ->where('whiteboard_id', $whiteboardId)
            ->where('user_id', $userId)
            ->first();
        if (! $request) {
            return null;
        }

        return DB::table('whiteboard_lease_queue')
            ->where('whiteboard_id', $whiteboardId)
            ->where('id', '<=', $request->id)
            ->count();
    }

    private function expireOwner(int $whiteboardId, int $userId, int $now): void
    {
        DB::table('whiteboard_leases')
            ->where('whiteboard_id', $whiteboardId)
            ->where('user_id', $userId)
            ->update([
                'user_id' => null,
                'token_hash' => null,
                'token_ciphertext' => null,
                'generation' => DB::raw('generation + 1'),
                'expires_at' => $now,
            ]);
    }

    private function revokeLease(int $whiteboardId, int $now): void
    {
        DB::table('whiteboard_leases')->where('whiteboard_id', $whiteboardId)->update([
            'user_id' => null,
            'token_hash' => null,
            'token_ciphertext' => null,
            'generation' => DB::raw('generation + 1'),
            'expires_at' => $now,
        ]);
    }

    private function leaseQuery(int $userId, int $whiteboardId, string $token, int $generation, int $now): Builder
    {
        return DB::table('whiteboard_leases')
            ->where('whiteboard_id', $whiteboardId)
            ->where('user_id', $userId)
            ->where('token_hash', hash('sha256', $token))
            ->where('generation', $generation)
            ->where('expires_at', '>', $now);
    }

    /** @template T
     * @param  Closure(): T  $operation
     * @return T
     */
    private function transaction(Closure $operation): mixed
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql') {
            try {
                return DB::transaction($operation, attempts: 3);
            } catch (Throwable $exception) {
                if ($this->isMysqlContention($exception)) {
                    throw new LeaseBusyException('MySQL ocupado; reintentos agotados.', 0, $exception);
                }
                throw $exception;
            }
        }

        if ($driver !== 'sqlite') {
            throw new InvalidArgumentException('El turno del lápiz requiere SQLite para pruebas o MySQL/InnoDB para la aplicación.');
        }

        return $this->transactionWithSqliteBusyRetry($operation);
    }

    /** @template T
     * @param  Closure(): T  $operation
     * @return T
     */
    private function transactionWithSqliteBusyRetry(Closure $operation): mixed
    {
        $connection = DB::connection();
        $nested = $connection->transactionLevel() > 0;
        $attempts = $nested ? 1 : 5;
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $callbackCompleted = false;
            try {
                return $connection->transaction(function () use ($operation, &$callbackCompleted) {
                    $result = $operation();
                    $callbackCompleted = true;

                    return $result;
                });
            } catch (Throwable $exception) {
                $cause = $exception;
                while ($cause !== null && ! $cause instanceof PDOException) {
                    $cause = $cause->getPrevious();
                }
                $code = $cause instanceof PDOException ? ($cause->errorInfo[1] ?? null) : null;
                if (! is_numeric($code) || (((int) $code & 255) !== 5)) {
                    throw $exception;
                }
                $pdo = $connection->getPdo();
                if ($nested) {
                    throw new LeaseBusyException('SQLite ocupado dentro de una transacción externa; no se reintentó.', 0, $exception);
                }
                if ($callbackCompleted && ! $pdo->inTransaction()) {
                    throw new LeaseBusyException('SQLite ocupado durante commit; resultado indeterminado, no se reintentó.', 0, $exception);
                }
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($attempt === $attempts) {
                    throw new LeaseBusyException('SQLite ocupado; reintentos agotados.', 0, $exception);
                }
                usleep(10000 * $attempt + random_int(0, 10000));
            }
        }

        throw new LeaseBusyException('Estado de reintento inesperado.');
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
