<?php

namespace Tests\Feature;

use App\Models\User;
use App\WhiteboardLease;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WhiteboardLeaseTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_lease_is_idempotent_expires_and_rejects_stale_tokens(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $outsider = User::factory()->create();
        $board = $this->createOpenBoard([[$owner, 'participant']]);
        $leases = new WhiteboardLease;

        $this->assertSame('not_found', $leases->acquire($outsider->id, $board)['state']);
        $first = $leases->acquire($owner->id, $board);
        $this->assertSame('granted', $first['state']);
        $this->assertSame(1, $first['generation']);
        $this->assertSame(64, strlen($first['token']));
        $this->assertSame($first['token'], Crypt::decryptString(DB::table('whiteboard_leases')->where('whiteboard_id', $board)->value('token_ciphertext')));

        $replay = $leases->acquire($owner->id, $board);
        $this->assertTrue($replay['replayed']);
        $this->assertSame($first['token'], $replay['token']);
        $this->assertSame($first['generation'], $replay['generation']);

        $renewed = $leases->renew($owner->id, $board, $first['token'], $first['generation']);
        $this->assertSame('renewed', $renewed['state']);
        $this->assertSame(now()->timestamp + 30, $renewed['expires_at']);

        $this->travel(30)->seconds();
        $expiredRenewal = $leases->renew($owner->id, $board, $first['token'], $first['generation']);
        $this->assertSame('conflict', $expiredRenewal['state']);

        $second = $leases->acquire($owner->id, $board);
        $this->assertSame('granted', $second['state']);
        $this->assertSame($first['generation'] + 1, $second['generation']);
        $this->assertSame('conflict', $leases->release($owner->id, $board, $first['token'], $first['generation'])['state']);
        $this->assertSame('released', $leases->release($owner->id, $board, $second['token'], $second['generation'])['state']);
    }

    public function test_waiting_requests_are_granted_in_fifo_order(): void
    {
        $instructor = User::factory()->create();
        $firstParticipant = User::factory()->create();
        $secondParticipant = User::factory()->create();
        $board = $this->createOpenBoard([
            [$instructor, 'instructor'],
            [$firstParticipant, 'participant'],
            [$secondParticipant, 'participant'],
        ]);
        $leases = new WhiteboardLease;

        $owner = $leases->acquire($instructor->id, $board);
        $firstQueued = $leases->acquire($firstParticipant->id, $board);
        $secondQueued = $leases->acquire($secondParticipant->id, $board);
        $this->assertSame(1, $firstQueued['queue_position']);
        $this->assertSame(2, $secondQueued['queue_position']);
        $this->assertSame('released', $leases->release($instructor->id, $board, $owner['token'], $owner['generation'])['state']);

        $secondPoll = $leases->acquire($secondParticipant->id, $board);
        $this->assertSame('queued', $secondPoll['state']);
        $this->assertSame(1, $secondPoll['queue_position']);
        $firstGrant = $leases->acquire($firstParticipant->id, $board);
        $this->assertSame('granted', $firstGrant['state']);
        $this->assertSame('released', $leases->release($firstParticipant->id, $board, $firstGrant['token'], $firstGrant['generation'])['state']);

        $secondGrant = $leases->acquire($secondParticipant->id, $board);
        $this->assertSame('granted', $secondGrant['state']);
        $this->assertGreaterThan($firstGrant['generation'], $secondGrant['generation']);
    }

    public function test_leaving_session_releases_the_lease_and_removes_the_waiting_request(): void
    {
        $instructor = User::factory()->create();
        $firstParticipant = User::factory()->create();
        $nextParticipant = User::factory()->create();
        $board = $this->createOpenBoard([
            [$instructor, 'instructor'],
            [$firstParticipant, 'participant'],
            [$nextParticipant, 'participant'],
        ]);
        $leases = new WhiteboardLease;
        $owner = $leases->acquire($instructor->id, $board);
        $leases->acquire($firstParticipant->id, $board);
        $leases->acquire($nextParticipant->id, $board);
        $sessionId = DB::table('whiteboards')->where('id', $board)->value('classroom_session_id');

        $leases->withdrawFromSession($firstParticipant->id, (int) $sessionId);
        $this->assertDatabaseMissing('whiteboard_lease_queue', ['whiteboard_id' => $board, 'user_id' => $firstParticipant->id]);
        $leases->withdrawFromSession($instructor->id, (int) $sessionId);
        $this->assertDatabaseHas('whiteboard_leases', [
            'whiteboard_id' => $board,
            'user_id' => null,
            'token_hash' => null,
            'token_ciphertext' => null,
            'generation' => $owner['generation'] + 1,
        ]);

        $next = $leases->acquire($nextParticipant->id, $board);
        $this->assertSame('granted', $next['state']);
        $this->assertGreaterThan($owner['generation'], $next['generation']);
    }

    public function test_leaving_session_clears_an_expired_lease(): void
    {
        $this->freezeTime();
        $instructor = User::factory()->create();
        $board = $this->createOpenBoard([[$instructor, 'instructor']]);
        $leases = new WhiteboardLease;
        $owner = $leases->acquire($instructor->id, $board);
        $sessionId = (int) DB::table('whiteboards')->where('id', $board)->value('classroom_session_id');

        $this->assertNotNull(DB::table('whiteboard_leases')->where('whiteboard_id', $board)->value('token_hash'));

        $this->travel(31)->seconds();
        $leases->withdrawFromSession($instructor->id, $sessionId);

        $this->assertDatabaseHas('whiteboard_leases', [
            'whiteboard_id' => $board,
            'user_id' => null,
            'token_hash' => null,
            'token_ciphertext' => null,
            'generation' => $owner['generation'] + 1,
        ]);
        $this->assertSame(now()->timestamp, (int) DB::table('whiteboard_leases')->where('whiteboard_id', $board)->value('expires_at'));
    }

    public function test_instructor_recovery_preempts_and_closed_sessions_reject_new_turns(): void
    {
        $instructor = User::factory()->create();
        $participant = User::factory()->create();
        $board = $this->createOpenBoard([[$instructor, 'instructor'], [$participant, 'participant']]);
        $leases = new WhiteboardLease;

        $participantLease = $leases->acquire($participant->id, $board);
        $recovered = $leases->recover($instructor->id, $board);
        $this->assertSame('granted', $recovered['state']);
        $this->assertGreaterThan($participantLease['generation'], $recovered['generation']);
        $this->assertSame('conflict', $leases->renew($participant->id, $board, $participantLease['token'], $participantLease['generation'])['state']);

        $sessionId = DB::table('whiteboards')->where('id', $board)->value('classroom_session_id');
        DB::table('classroom_sessions')->where('id', $sessionId)->update(['status' => 'closed', 'active_slot' => null]);
        $leases->closeSession((int) $sessionId);
        $this->assertDatabaseHas('whiteboard_leases', ['whiteboard_id' => $board, 'user_id' => null, 'token_hash' => null, 'token_ciphertext' => null]);
        $this->assertSame('closed', $leases->acquire($participant->id, $board)['state']);
        $this->assertSame('closed', $leases->recover($instructor->id, $board)['state']);
    }

    public function test_non_contention_database_errors_are_not_hidden(): void
    {
        $user = User::factory()->create();
        DB::statement('DROP TABLE whiteboards');

        $this->expectException(QueryException::class);
        (new WhiteboardLease)->acquire($user->id, 1);
    }

    /** @param array<int, array{0: User, 1: string}> $members */
    private function createOpenBoard(array $members): int
    {
        $now = now();
        $roomId = DB::table('classrooms')->insertGetId(['name' => 'Sala T07']);
        $sessionId = DB::table('classroom_sessions')->insertGetId([
            'classroom_id' => $roomId,
            'status' => 'open',
            'active_slot' => 1,
            'opened_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $boardId = DB::table('whiteboards')->insertGetId(['classroom_session_id' => $sessionId]);

        foreach ($members as [$user, $role]) {
            DB::table('classroom_memberships')->insert(['classroom_id' => $roomId, 'user_id' => $user->id, 'role' => $role]);
            DB::table('session_participations')->insert([
                'classroom_session_id' => $sessionId,
                'user_id' => $user->id,
                'joined_at' => $now,
                'left_at' => null,
            ]);
        }

        return $boardId;
    }
}
