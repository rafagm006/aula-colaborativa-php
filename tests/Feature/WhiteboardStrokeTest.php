<?php

namespace Tests\Feature;

use App\Events\WhiteboardCleared;
use App\Events\WhiteboardStrokeCommitted;
use App\Models\User;
use App\WhiteboardLease;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class WhiteboardStrokeTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_unauthenticated_outsiders_and_absent_members_cannot_create_strokes(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $board = $this->createBoard($user);
        $otherToken = $other->createToken('outsider')->plainTextToken;

        $this->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $this->payload($board))->assertUnauthorized();
        $this->withToken($otherToken)
            ->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $this->payload($board))
            ->assertNotFound();

        $absent = User::factory()->create();
        DB::table('classroom_memberships')->insert([
            'classroom_id' => $board['classroom_id'],
            'user_id' => $absent->id,
            'role' => 'participant',
        ]);
        auth()->forgetGuards();
        $this->withToken($absent->createToken('absent')->plainTextToken)
            ->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $this->payload($board))
            ->assertStatus(409);

        $this->assertDatabaseCount('whiteboard_strokes', 0);
    }

    public function test_stroke_validation_rejects_out_of_range_points_and_unexpected_fields(): void
    {
        $user = User::factory()->create();
        $board = $this->createBoard($user);
        $token = $user->createToken('writer')->plainTextToken;
        $invalidPoint = $this->payload($board, [['x' => 1.01, 'y' => 0.5]]);

        $this->withToken($token)
            ->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $invalidPoint)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['points.0.x']);

        $payload = $this->payload($board);
        $payload['admin'] = true;
        $this->withToken($token)
            ->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['request']);

        $this->assertDatabaseCount('whiteboard_strokes', 0);
        $this->assertDatabaseHas('whiteboards', ['id' => $board['id'], 'version' => 0]);
    }

    public function test_stroke_accepts_one_thousand_points_and_rejects_more_than_the_payload_limit(): void
    {
        $user = User::factory()->create();
        $board = $this->createBoard($user);
        $token = $user->createToken('writer')->plainTextToken;
        Event::fake([WhiteboardStrokeCommitted::class]);
        $points = array_fill(0, 1000, ['x' => 0.5, 'y' => 0.5]);

        $accepted = $this->withToken($token)
            ->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $this->payload($board, $points))
            ->assertCreated()
            ->json('data.points');
        $this->assertCount(1000, $accepted);
        auth()->forgetGuards();

        $tooMany = $this->payload($board, array_fill(0, 1001, ['x' => 0.5, 'y' => 0.5]));
        $tooMany['client_stroke_id'] = 'not-a-uuid';
        $this->withToken($token)
            ->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $tooMany)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['client_stroke_id', 'points']);

        $oversized = $this->payload($board);
        $oversized['padding'] = str_repeat('x', 70_000);
        auth()->forgetGuards();
        $this->call(
            'POST',
            "/api/v1/whiteboards/{$board['id']}/strokes",
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            ],
            json_encode($oversized, JSON_THROW_ON_ERROR),
        )->assertStatus(413);

        $this->assertDatabaseCount('whiteboard_strokes', 1);
        $this->assertDatabaseHas('whiteboards', ['id' => $board['id'], 'version' => 1]);
    }

    public function test_committed_stroke_is_durable_monotonic_and_event_waits_for_outer_commit(): void
    {
        $user = User::factory()->create();
        $board = $this->createBoard($user);
        $token = $user->createToken('writer')->plainTextToken;
        $stroke = $this->payload($board);
        Event::fake([WhiteboardStrokeCommitted::class]);

        DB::transaction(function () use ($board, $token, $stroke): void {
            $this->withToken($token)
                ->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $stroke)
                ->assertCreated()
                ->assertJsonPath('data.version', 1);

            Event::assertNotDispatched(WhiteboardStrokeCommitted::class);
        });

        Event::assertDispatched(WhiteboardStrokeCommitted::class, function (WhiteboardStrokeCommitted $event) use ($board, $stroke): bool {
            return $event->broadcastWith() === [
                'event' => 'board.stroke.committed',
                'board_id' => $board['id'],
                'version' => 1,
                'client_stroke_id' => $stroke['client_stroke_id'],
                'points' => $stroke['points'],
            ];
        });
        $this->assertDatabaseHas('whiteboard_strokes', [
            'whiteboard_id' => $board['id'],
            'version' => 1,
            'user_id' => $user->id,
        ]);
        $this->assertDatabaseHas('whiteboards', ['id' => $board['id'], 'version' => 1]);
    }

    public function test_retry_of_same_client_stroke_is_idempotent(): void
    {
        $user = User::factory()->create();
        $board = $this->createBoard($user);
        $token = $user->createToken('writer')->plainTextToken;
        $payload = $this->payload($board);
        Event::fake([WhiteboardStrokeCommitted::class]);

        $first = $this->withToken($token)
            ->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $payload)
            ->assertCreated()
            ->json('data');
        auth()->forgetGuards();
        $retry = $this->withToken($token)
            ->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $payload)
            ->assertOk()
            ->assertJsonPath('replayed', true)
            ->json('data');

        $this->assertSame($first, $retry);
        DB::table('whiteboard_strokes')
            ->where('whiteboard_id', $board['id'])
            ->where('client_stroke_id', $payload['client_stroke_id'])
            ->update(['points' => null]);
        auth()->forgetGuards();
        $afterRetention = $this->withToken($token)
            ->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $payload)
            ->assertOk()
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('data.version', 1)
            ->json('data');
        $this->assertSame([], $afterRetention['points']);

        $differentPayload = $payload;
        $differentPayload['points'][0]['x'] = 0.8;
        auth()->forgetGuards();
        $this->withToken($token)
            ->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $differentPayload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
        $this->assertDatabaseCount('whiteboard_strokes', 1);
        $this->assertDatabaseHas('whiteboards', ['id' => $board['id'], 'version' => 1]);
        Event::assertDispatchedTimes(WhiteboardStrokeCommitted::class, 1);
    }

    public function test_write_rejects_foreign_stale_and_expired_lease_credentials(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $participant = User::factory()->create();
        $board = $this->createBoard($owner, $participant);
        $ownerToken = $owner->createToken('writer')->plainTextToken;
        $instructorToken = User::findOrFail($board['instructor_id'])->createToken('instructor')->plainTextToken;
        $foreignPayload = [
            'client_stroke_id' => (string) Str::uuid(),
            'lease_token' => $board['lease']['token'],
            'generation' => $board['lease']['generation'],
            'points' => [['x' => 0.2, 'y' => 0.4]],
        ];

        $this->withToken($instructorToken)
            ->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $foreignPayload)
            ->assertStatus(409);

        $stalePayload = $this->payload($board);
        $ownerLease = $board['lease'];
        app(WhiteboardLease::class)->release($owner->id, $board['id'], $ownerLease['token'], $ownerLease['generation']);
        $newLease = app(WhiteboardLease::class)->acquire($owner->id, $board['id']);
        auth()->forgetGuards();
        $this->withToken($ownerToken)
            ->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $stalePayload)
            ->assertStatus(409);

        $board['lease'] = $newLease;
        $expiredPayload = $this->payload($board);
        $this->travel(30)->seconds();
        $this->withToken($ownerToken)
            ->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $expiredPayload)
            ->assertStatus(409);

        $this->assertSame(2, $newLease['generation']);
        $this->assertDatabaseCount('whiteboard_strokes', 0);
        $this->assertDatabaseHas('whiteboards', ['id' => $board['id'], 'version' => 0]);
    }

    public function test_changes_are_ordered_paginated_and_return_resync_required_for_missing_history(): void
    {
        $user = User::factory()->create();
        $board = $this->createBoard($user);
        $createdAt = now();
        $rows = [];
        for ($version = 1; $version <= 201; $version++) {
            $rows[] = [
                'whiteboard_id' => $board['id'],
                'user_id' => $user->id,
                'client_stroke_id' => (string) Str::uuid(),
                'version' => $version,
                'points' => '[{"x":0.2,"y":0.4}]',
                'created_at' => $createdAt,
            ];
        }
        DB::table('whiteboard_strokes')->insert($rows);
        DB::table('whiteboards')->where('id', $board['id'])->update(['version' => 201]);
        $token = $user->createToken('reader')->plainTextToken;

        $firstPage = $this->withToken($token)
            ->getJson("/api/v1/whiteboards/{$board['id']}/changes?after_version=0")
            ->assertOk()
            ->assertJsonPath('data.current_version', 201)
            ->assertJsonPath('data.has_more', true)
            ->json('data.changes');
        $this->assertCount(200, $firstPage);
        $this->assertSame(1, $firstPage[0]['version']);
        $this->assertSame(200, $firstPage[199]['version']);

        $lastPage = $this->withToken($token)
            ->getJson("/api/v1/whiteboards/{$board['id']}/changes?after_version=200")
            ->assertOk()
            ->assertJsonPath('data.has_more', false)
            ->json('data.changes');
        $this->assertCount(1, $lastPage);
        $this->assertSame(201, $lastPage[0]['version']);

        DB::table('whiteboard_strokes')->where('whiteboard_id', $board['id'])->where('version', 201)->delete();
        $this->withToken($token)
            ->getJson("/api/v1/whiteboards/{$board['id']}/changes?after_version=200")
            ->assertStatus(409)
            ->assertJsonPath('code', 'RESYNC_REQUIRED');

        DB::table('whiteboard_strokes')->where('whiteboard_id', $board['id'])->where('version', 150)->delete();
        auth()->forgetGuards();
        $this->withToken($token)
            ->getJson("/api/v1/whiteboards/{$board['id']}/changes?after_version=149")
            ->assertStatus(409)
            ->assertJsonPath('code', 'RESYNC_REQUIRED');
    }

    public function test_only_instructor_can_confirm_clear_and_clear_is_a_versioned_operation(): void
    {
        $participant = User::factory()->create();
        $board = $this->createBoard($participant);
        $participantToken = $participant->createToken('participant')->plainTextToken;
        $instructor = User::findOrFail($board['instructor_id']);
        $instructorToken = $instructor->createToken('instructor')->plainTextToken;
        Event::fake([WhiteboardStrokeCommitted::class, WhiteboardCleared::class]);

        $this->withToken($instructorToken)
            ->postJson("/api/v1/whiteboards/{$board['id']}/clear", ['client_clear_id' => (string) Str::uuid()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirmation']);

        auth()->forgetGuards();
        $this->withToken($participantToken)
            ->postJson("/api/v1/whiteboards/{$board['id']}/clear", [
                'client_clear_id' => (string) Str::uuid(),
                'confirmation' => 'CLEAR',
            ])
            ->assertForbidden();

        auth()->forgetGuards();
        $stroke = $this->withToken($participantToken)
            ->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $this->payload($board))
            ->assertCreated()
            ->json('data');
        $clearPayload = ['client_clear_id' => (string) Str::uuid(), 'confirmation' => 'CLEAR'];

        auth()->forgetGuards();
        $clear = $this->withToken($instructorToken)
            ->postJson("/api/v1/whiteboards/{$board['id']}/clear", $clearPayload)
            ->assertCreated()
            ->assertJsonPath('data.type', 'clear')
            ->assertJsonPath('data.version', 2)
            ->json('data');
        $this->assertSame([], $clear['points']);
        $this->assertArrayNotHasKey('user_id', $clear);

        auth()->forgetGuards();
        $this->withToken($instructorToken)
            ->postJson("/api/v1/whiteboards/{$board['id']}/clear", $clearPayload)
            ->assertOk()
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('data.version', 2);
        $this->assertSame(1, $stroke['version']);
        auth()->forgetGuards();
        $afterClearStroke = $this->withToken($participantToken)
            ->postJson("/api/v1/whiteboards/{$board['id']}/strokes", $this->payload($board))
            ->assertCreated()
            ->assertJsonPath('data.version', 3)
            ->json('data');
        $this->assertNotSame($stroke['client_stroke_id'], $afterClearStroke['client_stroke_id']);
        $this->assertDatabaseHas('whiteboard_strokes', [
            'whiteboard_id' => $board['id'],
            'operation_type' => 'clear',
            'version' => 2,
            'points' => null,
        ]);
        $this->assertDatabaseHas('whiteboards', ['id' => $board['id'], 'version' => 3]);

        auth()->forgetGuards();
        $changes = $this->withToken($participantToken)
            ->getJson("/api/v1/whiteboards/{$board['id']}/changes?after_version=0")
            ->assertOk()
            ->json('data.changes');
        $this->assertCount(2, $changes);
        $this->assertSame('clear', $changes[0]['type']);
        $this->assertSame([], $changes[0]['points']);
        $this->assertArrayNotHasKey('user_id', $changes[0]);
        $this->assertSame('stroke', $changes[1]['type']);
        $this->assertSame(3, $changes[1]['version']);
        $this->assertNotSame($stroke['client_stroke_id'], $changes[1]['client_stroke_id']);
        auth()->forgetGuards();
        $this->withToken($participantToken)
            ->getJson("/api/v1/whiteboards/{$board['id']}/changes?after_version=1")
            ->assertOk()
            ->assertJsonPath('data.changes.0.version', 2)
            ->assertJsonPath('data.changes.1.version', 3);
        Event::assertDispatchedTimes(WhiteboardStrokeCommitted::class, 2);
        Event::assertDispatchedTimes(WhiteboardCleared::class, 1);
        $this->assertSame([
            'event' => 'board.cleared',
            'board_id' => $board['id'],
            'version' => 2,
        ], (new WhiteboardCleared($board['id'], 2))->broadcastWith());
    }

    public function test_private_channel_auth_uses_sanctum_and_requires_open_session_presence(): void
    {
        $user = User::factory()->create();
        $outsider = User::factory()->create();
        $board = $this->createBoard($user);
        $channelRequest = ['socket_id' => '1234.5678', 'channel_name' => "private-board.{$board['id']}"];
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');

        $this->postJson('/api/v1/broadcasting/auth', $channelRequest)->assertUnauthorized();
        auth()->forgetGuards();
        $this->withToken($outsider->createToken('outsider')->plainTextToken)
            ->postJson('/api/v1/broadcasting/auth', $channelRequest)
            ->assertForbidden();

        auth()->forgetGuards();
        $memberToken = $user->createToken('member')->plainTextToken;
        $this->withToken($memberToken)
            ->postJson('/api/v1/broadcasting/auth', $channelRequest)
            ->assertOk()
            ->assertJsonStructure(['auth']);

        DB::table('session_participations')
            ->where('classroom_session_id', $board['session_id'])
            ->where('user_id', $user->id)
            ->update(['left_at' => now(), 'updated_at' => now()]);
        auth()->forgetGuards();
        $this->withToken($memberToken)
            ->postJson('/api/v1/broadcasting/auth', $channelRequest)
            ->assertForbidden();
        auth()->forgetGuards();
        $this->withToken($memberToken)
            ->getJson("/api/v1/whiteboards/{$board['id']}/changes?after_version=0")
            ->assertStatus(409);

        $absent = User::factory()->create();
        DB::table('classroom_memberships')->insert([
            'classroom_id' => $board['classroom_id'],
            'user_id' => $absent->id,
            'role' => 'participant',
        ]);
        auth()->forgetGuards();
        $this->withToken($absent->createToken('absent')->plainTextToken)
            ->postJson('/api/v1/broadcasting/auth', $channelRequest)
            ->assertForbidden();

        DB::table('classroom_sessions')->where('id', $board['session_id'])->update(['status' => 'closed', 'active_slot' => null]);
        auth()->forgetGuards();
        $this->withToken($user->createToken('closed-session')->plainTextToken)
            ->postJson('/api/v1/broadcasting/auth', $channelRequest)
            ->assertForbidden();
    }

    /** @return array{id: int, classroom_id: int, session_id: int, instructor_id: int, lease: array{state: string, token: string, generation: int}} */
    private function createBoard(User $owner, ?User $secondMember = null): array
    {
        $instructor = User::factory()->create();
        $now = now();
        $classroomId = DB::table('classrooms')->insertGetId([
            'name' => 'Sala T08',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('classroom_memberships')->insert([
            ['classroom_id' => $classroomId, 'user_id' => $instructor->id, 'role' => 'instructor', 'created_at' => $now, 'updated_at' => $now],
            ['classroom_id' => $classroomId, 'user_id' => $owner->id, 'role' => 'participant', 'created_at' => $now, 'updated_at' => $now],
        ]);
        if ($secondMember !== null) {
            DB::table('classroom_memberships')->insert([
                'classroom_id' => $classroomId,
                'user_id' => $secondMember->id,
                'role' => 'participant',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $sessionId = DB::table('classroom_sessions')->insertGetId([
            'classroom_id' => $classroomId,
            'status' => 'open',
            'active_slot' => 1,
            'opened_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('session_participations')->insert([
            ['classroom_session_id' => $sessionId, 'user_id' => $instructor->id, 'joined_at' => $now, 'left_at' => null, 'created_at' => $now, 'updated_at' => $now],
            ['classroom_session_id' => $sessionId, 'user_id' => $owner->id, 'joined_at' => $now, 'left_at' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
        if ($secondMember !== null) {
            DB::table('session_participations')->insert([
                'classroom_session_id' => $sessionId,
                'user_id' => $secondMember->id,
                'joined_at' => $now,
                'left_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $boardId = DB::table('whiteboards')->insertGetId([
            'classroom_session_id' => $sessionId,
            'version' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $lease = app(WhiteboardLease::class)->acquire($owner->id, $boardId);

        return ['id' => $boardId, 'classroom_id' => $classroomId, 'session_id' => $sessionId, 'instructor_id' => $instructor->id, 'lease' => $lease];
    }

    /** @param array{id: int, lease: array{token: string, generation: int}} $board
     * @param  array<int, array{x: int|float, y: int|float}>  $points
     * @return array{client_stroke_id: string, lease_token: string, generation: int, points: array<int, array{x: int|float, y: int|float}>}
     */
    private function payload(array $board, array $points = [['x' => 0.2, 'y' => 0.4]]): array
    {
        return [
            'client_stroke_id' => (string) Str::uuid(),
            'lease_token' => $board['lease']['token'],
            'generation' => $board['lease']['generation'],
            'points' => $points,
        ];
    }
}
