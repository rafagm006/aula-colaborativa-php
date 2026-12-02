<?php

namespace Tests\Feature;

use App\ClassroomMembership;
use App\ClassroomRole;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClassroomMembershipTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_membership_belongs_only_to_sessions_of_its_classroom(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $classroom = DB::table('classrooms')->insertGetId(['name' => 'Sala']);
        $otherClassroom = DB::table('classrooms')->insertGetId(['name' => 'Otra']);
        $session = DB::table('classroom_sessions')->insertGetId(['classroom_id' => $classroom]);
        $otherSession = DB::table('classroom_sessions')->insertGetId(['classroom_id' => $otherClassroom]);
        DB::table('classroom_memberships')->insert(['classroom_id' => $classroom, 'user_id' => $user->id]);
        $lookup = new ClassroomMembership;

        $this->assertTrue($lookup->includesUserInSession($user->id, $session));
        $this->assertFalse($lookup->includesUserInSession($user->id, $otherSession));
        $this->assertFalse($lookup->includesUserInSession($other->id, $session));
        $this->assertFalse($lookup->includesUserInSession($user->id, 999999));

        DB::table('classroom_memberships')->where('classroom_id', $classroom)->where('user_id', $user->id)->delete();
        $this->assertFalse($lookup->includesUserInSession($user->id, $session));
    }

    public function test_session_membership_has_an_explicit_classroom_role(): void
    {
        $instructor = User::factory()->create();
        $participant = User::factory()->create();
        $classroom = DB::table('classrooms')->insertGetId(['name' => 'Sala']);
        $session = DB::table('classroom_sessions')->insertGetId(['classroom_id' => $classroom]);
        DB::table('classroom_memberships')->insert([
            ['classroom_id' => $classroom, 'user_id' => $instructor->id, 'role' => ClassroomRole::Instructor->value],
            ['classroom_id' => $classroom, 'user_id' => $participant->id, 'role' => ClassroomRole::Participant->value],
        ]);

        $lookup = new ClassroomMembership;

        $this->assertTrue($lookup->hasRoleInSession($instructor->id, $session, ClassroomRole::Instructor));
        $this->assertFalse($lookup->hasRoleInSession($participant->id, $session, ClassroomRole::Instructor));
        $this->assertTrue($lookup->hasRoleInSession($participant->id, $session, ClassroomRole::Participant));
    }
}
