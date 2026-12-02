<?php

namespace Tests\Feature;

use App\ClassroomRole;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Command\Command;
use Tests\TestCase;

class ClassroomSessionFlowTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_instructor_opens_one_session_members_join_and_leave_and_close_is_final(): void
    {
        $instructor = User::factory()->create();
        $participant = User::factory()->create();
        $outsider = User::factory()->create();
        $classroom = $this->createClassroom($instructor, $participant);
        $instructorToken = $instructor->createToken('instructor')->plainTextToken;
        $participantToken = $participant->createToken('participant')->plainTextToken;
        $outsiderToken = $outsider->createToken('outsider')->plainTextToken;

        $this->withToken($outsiderToken)->getJson("/api/v1/classrooms/{$classroom}/sessions")->assertNotFound();
        auth()->forgetGuards();
        $this->withToken($participantToken)->postJson("/api/v1/classrooms/{$classroom}/sessions")->assertForbidden();
        auth()->forgetGuards();

        $opened = $this->withToken($instructorToken)
            ->postJson("/api/v1/classrooms/{$classroom}/sessions")
            ->assertCreated()
            ->assertJsonPath('data.status', 'open')
            ->json('data');
        $sessionId = $opened['id'];
        auth()->forgetGuards();

        $this->withToken($instructorToken)
            ->postJson("/api/v1/classrooms/{$classroom}/sessions")
            ->assertStatus(409);
        auth()->forgetGuards();

        $this->withToken($participantToken)
            ->postJson("/api/v1/sessions/{$sessionId}/participants/me")
            ->assertOk()
            ->assertJsonPath('data.user_id', $participant->id);
        auth()->forgetGuards();

        $this->withToken($participantToken)
            ->postJson("/api/v1/sessions/{$sessionId}/participants/me")
            ->assertOk();
        auth()->forgetGuards();

        $this->withToken($participantToken)
            ->getJson("/api/v1/sessions/{$sessionId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonCount(2, 'data.participants');
        auth()->forgetGuards();

        $this->withToken($participantToken)
            ->deleteJson("/api/v1/sessions/{$sessionId}/participants/me")
            ->assertNoContent();
        auth()->forgetGuards();

        $this->withToken($instructorToken)
            ->patchJson("/api/v1/sessions/{$sessionId}/close")
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');
        auth()->forgetGuards();

        $this->withToken($instructorToken)
            ->patchJson("/api/v1/sessions/{$sessionId}/close")
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');
        auth()->forgetGuards();

        $this->withToken($participantToken)
            ->postJson("/api/v1/sessions/{$sessionId}/participants/me")
            ->assertStatus(410);
        auth()->forgetGuards();

        $this->withToken($instructorToken)
            ->getJson("/api/v1/classrooms/{$classroom}/sessions")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->assertDatabaseHas('classroom_sessions', ['id' => $sessionId, 'status' => 'closed', 'active_slot' => null]);
        $this->assertDatabaseHas('session_participations', ['classroom_session_id' => $sessionId, 'user_id' => $participant->id]);
        $this->assertNotNull(DB::table('session_participations')->where('classroom_session_id', $sessionId)->where('user_id', $participant->id)->value('left_at'));
    }

    public function test_membership_cli_creates_assigns_and_removes_without_orphaning_instructor(): void
    {
        $instructor = User::factory()->create();
        $participant = User::factory()->create();

        $this->artisan('aula:classroom:create', ['name' => 'Aula de prueba', 'instructor_email' => $instructor->email])
            ->assertExitCode(Command::SUCCESS);
        $classroomId = DB::table('classrooms')->where('name', 'Aula de prueba')->value('id');

        $this->assertDatabaseHas('classroom_memberships', [
            'classroom_id' => $classroomId,
            'user_id' => $instructor->id,
            'role' => ClassroomRole::Instructor->value,
        ]);

        $this->artisan('aula:classroom:add-member', [
            'classroom' => $classroomId,
            'email' => $participant->email,
        ])->assertExitCode(Command::SUCCESS);
        $this->assertDatabaseHas('classroom_memberships', [
            'classroom_id' => $classroomId,
            'user_id' => $participant->id,
            'role' => ClassroomRole::Participant->value,
        ]);

        $this->artisan('aula:classroom:remove-member', [
            'classroom' => $classroomId,
            'email' => $instructor->email,
        ])->assertExitCode(Command::FAILURE);
        $this->assertDatabaseHas('classroom_memberships', ['classroom_id' => $classroomId, 'user_id' => $instructor->id]);

        $this->artisan('aula:classroom:remove-member', [
            'classroom' => $classroomId,
            'email' => $participant->email,
        ])->assertExitCode(Command::SUCCESS);
        $this->assertDatabaseMissing('classroom_memberships', ['classroom_id' => $classroomId, 'user_id' => $participant->id]);
    }

    public function test_removing_a_participant_from_open_session_ends_only_presence(): void
    {
        $instructor = User::factory()->create();
        $participant = User::factory()->create();
        $classroom = $this->createClassroom($instructor, $participant);
        $instructorToken = $instructor->createToken('instructor')->plainTextToken;
        $participantToken = $participant->createToken('participant')->plainTextToken;

        $sessionId = $this->withToken($instructorToken)
            ->postJson("/api/v1/classrooms/{$classroom}/sessions")
            ->assertCreated()
            ->json('data.id');
        auth()->forgetGuards();

        $this->withToken($participantToken)
            ->postJson("/api/v1/sessions/{$sessionId}/participants/me")
            ->assertOk();
        auth()->forgetGuards();

        $this->artisan('aula:classroom:remove-member', [
            'classroom' => $classroom,
            'email' => $participant->email,
        ])->assertExitCode(Command::SUCCESS);

        $this->assertNotNull(DB::table('session_participations')->where('classroom_session_id', $sessionId)->where('user_id', $participant->id)->value('left_at'));
        $this->withToken($participantToken)->getJson("/api/v1/sessions/{$sessionId}")->assertNotFound();
        auth()->forgetGuards();
        $this->withToken($participantToken)->postJson("/api/v1/sessions/{$sessionId}/participants/me")->assertNotFound();
        $this->assertDatabaseMissing('session_participations', [
            'classroom_session_id' => $sessionId,
            'user_id' => $participant->id,
            'left_at' => null,
        ]);
    }

    private function createClassroom(User $instructor, User $participant): int
    {
        $classroomId = DB::table('classrooms')->insertGetId(['name' => 'Sala de prueba']);
        DB::table('classroom_memberships')->insert([
            ['classroom_id' => $classroomId, 'user_id' => $instructor->id, 'role' => ClassroomRole::Instructor->value],
            ['classroom_id' => $classroomId, 'user_id' => $participant->id, 'role' => ClassroomRole::Participant->value],
        ]);

        return $classroomId;
    }
}
