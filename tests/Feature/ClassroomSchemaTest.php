<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClassroomSchemaTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_user_cannot_have_duplicate_memberships_in_one_classroom(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());

        $user = User::factory()->create();
        $classroom = DB::table('classrooms')->insertGetId(['name' => 'Sala']);
        DB::table('classroom_memberships')->insert(['classroom_id' => $classroom, 'user_id' => $user->id]);

        $this->assertDatabaseHas('classroom_memberships', [
            'classroom_id' => $classroom,
            'user_id' => $user->id,
            'role' => 'participant',
        ]);

        $this->expectException(QueryException::class);
        DB::table('classroom_memberships')->insert(['classroom_id' => $classroom, 'user_id' => $user->id]);
    }

    public function test_a_whiteboard_cannot_reference_a_missing_session(): void
    {
        $this->expectException(QueryException::class);
        DB::table('whiteboards')->insert(['classroom_session_id' => 99999]);
    }

    public function test_a_session_cannot_have_two_whiteboards(): void
    {
        $classroom = DB::table('classrooms')->insertGetId(['name' => 'Sala']);
        $session = DB::table('classroom_sessions')->insertGetId(['classroom_id' => $classroom]);
        DB::table('whiteboards')->insert(['classroom_session_id' => $session]);

        $this->expectException(QueryException::class);
        DB::table('whiteboards')->insert(['classroom_session_id' => $session]);
    }

    public function test_distinct_sessions_can_have_separate_whiteboards(): void
    {
        $classroom = DB::table('classrooms')->insertGetId(['name' => 'Sala']);
        $first = DB::table('classroom_sessions')->insertGetId(['classroom_id' => $classroom]);
        $second = DB::table('classroom_sessions')->insertGetId(['classroom_id' => $classroom]);

        DB::table('whiteboards')->insert(['classroom_session_id' => $first]);
        DB::table('whiteboards')->insert(['classroom_session_id' => $second]);

        $this->assertDatabaseCount('whiteboards', 2);
    }

    public function test_a_user_cannot_have_duplicate_participations_in_one_session(): void
    {
        $user = User::factory()->create();
        $classroom = DB::table('classrooms')->insertGetId(['name' => 'Sala']);
        $session = DB::table('classroom_sessions')->insertGetId(['classroom_id' => $classroom]);
        DB::table('session_participations')->insert(['classroom_session_id' => $session, 'user_id' => $user->id]);

        $this->expectException(QueryException::class);
        DB::table('session_participations')->insert(['classroom_session_id' => $session, 'user_id' => $user->id]);
    }
}
