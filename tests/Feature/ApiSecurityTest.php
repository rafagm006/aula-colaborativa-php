<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ApiSecurityTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_login_uses_credentials_and_revoked_token_is_rejected(): void
    {
        $user = User::factory()->create(['password' => 'valid-password']);
        $this->postJson('/api/v1/token', ['email' => $user->email, 'password' => 'wrong-password'])->assertUnauthorized();
        $login = $this->postJson('/api/v1/token', ['email' => $user->email, 'password' => 'valid-password'])->assertOk();
        $token = $login->json('token');
        auth()->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/classrooms')->assertOk();
        auth()->forgetGuards();
        $identity = $this->withToken($token)->getJson('/api/v1/me')->assertOk();
        $identity->assertJsonStructure(['data' => ['id', 'name', 'email']]);
        $this->assertArrayNotHasKey('password', $identity->json('data'));
        $this->assertArrayNotHasKey('remember_token', $identity->json('data'));
        auth()->forgetGuards();
        $this->withToken($token)->deleteJson('/api/v1/token')->assertOk();
        auth()->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/classrooms')->assertUnauthorized();
    }

    public function test_unauthenticated_and_nonmembers_cannot_read_or_acquire(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $room = DB::table('classrooms')->insertGetId(['name' => 'Privada']);
        $session = DB::table('classroom_sessions')->insertGetId(['classroom_id' => $room]);
        $board = DB::table('whiteboards')->insertGetId(['classroom_session_id' => $session]);
        DB::table('classroom_memberships')->insert(['classroom_id' => $room, 'user_id' => $user->id]);
        $otherToken = $other->createToken('test')->plainTextToken;
        $this->getJson('/api/v1/classrooms')->assertUnauthorized();
        auth()->forgetGuards();
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->postJson("/api/v1/whiteboards/$board/lease")->assertUnauthorized();
        auth()->forgetGuards();
        $this->withToken($otherToken)->getJson("/api/v1/classrooms/$room/sessions")->assertNotFound();
        auth()->forgetGuards();
        $this->withToken($otherToken)->postJson("/api/v1/whiteboards/$board/lease")->assertNotFound();
        auth()->forgetGuards();
        $this->withToken($otherToken)->getJson('/api/v1/classrooms')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('whiteboard_leases', 0);
    }

    public function test_lease_operations_reject_wrong_owner_and_expired_generation(): void
    {
        $this->freezeTime();
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $room = DB::table('classrooms')->insertGetId(['name' => 'Sala']);
        $session = DB::table('classroom_sessions')->insertGetId(['classroom_id' => $room]);
        $board = DB::table('whiteboards')->insertGetId(['classroom_session_id' => $session]);
        DB::table('classroom_sessions')->where('id', $session)->update(['status' => 'open', 'active_slot' => 1, 'opened_at' => now()]);
        DB::table('classroom_memberships')->insert([['classroom_id' => $room, 'user_id' => $owner->id], ['classroom_id' => $room, 'user_id' => $other->id]]);
        DB::table('session_participations')->insert([
            ['classroom_session_id' => $session, 'user_id' => $owner->id, 'joined_at' => now()],
            ['classroom_session_id' => $session, 'user_id' => $other->id, 'joined_at' => now()],
        ]);
        $ownerToken = $owner->createToken('owner')->plainTextToken;
        $otherToken = $other->createToken('other')->plainTextToken;
        auth()->forgetGuards();
        $lease = $this->withToken($ownerToken)->postJson("/api/v1/whiteboards/$board/lease")->assertCreated()->json('data');
        auth()->forgetGuards();
        $this->withToken($otherToken)->postJson("/api/v1/whiteboards/$board/lease")->assertStatus(202)->assertJson(['data' => ['queued' => true, 'position' => 1]]);
        auth()->forgetGuards();
        $this->withToken($otherToken)->deleteJson("/api/v1/whiteboards/$board/lease", $lease)->assertStatus(409);
        $this->travel(30)->seconds();
        auth()->forgetGuards();
        $this->withToken($ownerToken)->putJson("/api/v1/whiteboards/$board/lease", $lease)->assertStatus(409);
        auth()->forgetGuards();
        $next = $this->withToken($otherToken)->postJson("/api/v1/whiteboards/$board/lease")->assertCreated()->json('data');
        $this->assertGreaterThan($lease['generation'], $next['generation']);
        auth()->forgetGuards();
        $this->withToken($ownerToken)->deleteJson("/api/v1/whiteboards/$board/lease", $lease)->assertStatus(409);
    }

    public function test_only_an_instructor_can_recover_an_active_lease(): void
    {
        $instructor = User::factory()->create();
        $participant = User::factory()->create();
        $room = DB::table('classrooms')->insertGetId(['name' => 'Sala T07']);
        $session = DB::table('classroom_sessions')->insertGetId([
            'classroom_id' => $room,
            'status' => 'open',
            'active_slot' => 1,
            'opened_at' => now(),
        ]);
        $board = DB::table('whiteboards')->insertGetId(['classroom_session_id' => $session]);
        DB::table('classroom_memberships')->insert([
            ['classroom_id' => $room, 'user_id' => $instructor->id, 'role' => 'instructor'],
            ['classroom_id' => $room, 'user_id' => $participant->id, 'role' => 'participant'],
        ]);
        DB::table('session_participations')->insert([
            ['classroom_session_id' => $session, 'user_id' => $instructor->id, 'joined_at' => now()],
            ['classroom_session_id' => $session, 'user_id' => $participant->id, 'joined_at' => now()],
        ]);
        $instructorToken = $instructor->createToken('instructor')->plainTextToken;
        $participantToken = $participant->createToken('participant')->plainTextToken;
        auth()->forgetGuards();
        $participantLease = $this->withToken($participantToken)->postJson("/api/v1/whiteboards/$board/lease")->assertCreated()->json('data');
        auth()->forgetGuards();
        $this->withToken($participantToken)->postJson("/api/v1/whiteboards/$board/lease/recover")->assertStatus(403);
        auth()->forgetGuards();
        $recovered = $this->withToken($instructorToken)->postJson("/api/v1/whiteboards/$board/lease/recover")->assertCreated()->json('data');
        $this->assertGreaterThan($participantLease['generation'], $recovered['generation']);
        auth()->forgetGuards();
        $this->withToken($participantToken)->putJson("/api/v1/whiteboards/$board/lease", $participantLease)->assertStatus(409);
    }

    public function test_unknown_account_and_wrong_password_return_identical_errors(): void
    {
        $user = User::factory()->create(['password' => 'valid-password']);
        $wrong = $this->postJson('/api/v1/token', ['email' => $user->email, 'password' => 'wrong'])->assertUnauthorized();
        $unknown = $this->postJson('/api/v1/token', ['email' => 'unknown@example.invalid', 'password' => 'wrong'])->assertUnauthorized();
        $this->assertSame($wrong->json(), $unknown->json());
    }

    public function test_expired_token_is_rejected(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['password' => 'valid-password']);
        $token = $this->postJson('/api/v1/token', ['email' => $user->email, 'password' => 'valid-password'])->assertOk()->json('token');
        $this->travel(25)->hours();
        auth()->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/classrooms')->assertUnauthorized();
    }

    public function test_login_rate_limit_rejects_a_sixth_request(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/token', ['email' => 'unknown@example.invalid', 'password' => 'wrong'])->assertUnauthorized();
        }
        $this->postJson('/api/v1/token', ['email' => 'unknown@example.invalid', 'password' => 'wrong'])->assertTooManyRequests();
    }
}
