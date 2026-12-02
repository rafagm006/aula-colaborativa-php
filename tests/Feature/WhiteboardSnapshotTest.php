<?php

namespace Tests\Feature;

use App\Jobs\CompactWhiteboard;
use App\Jobs\DiscoverDirtyWhiteboards;
use App\Jobs\PruneWhiteboardHistory;
use App\Models\User;
use App\WhiteboardSnapshotHealth;
use App\WhiteboardSnapshotter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class WhiteboardSnapshotTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_compaction_keeps_current_and_previous_snapshots_and_is_idempotent(): void
    {
        [$whiteboardId, $userId] = $this->createWhiteboard();
        $this->insertStroke($whiteboardId, $userId, 1);
        DB::table('whiteboards')->where('id', $whiteboardId)->update(['version' => 1]);

        $first = app(WhiteboardSnapshotter::class)->compact($whiteboardId);
        $this->assertSame(['state' => 'snapshotted', 'version' => 1, 'has_more' => false], $first);
        $this->assertDatabaseHas('whiteboard_snapshots', [
            'whiteboard_id' => $whiteboardId,
            'slot' => 'current',
            'version' => 1,
        ]);

        $this->insertStroke($whiteboardId, $userId, 2);
        DB::table('whiteboards')->where('id', $whiteboardId)->update(['version' => 2]);
        $second = app(WhiteboardSnapshotter::class)->compact($whiteboardId);
        $this->assertSame(['state' => 'snapshotted', 'version' => 2, 'has_more' => false], $second);
        $this->assertDatabaseHas('whiteboard_snapshots', [
            'whiteboard_id' => $whiteboardId,
            'slot' => 'previous',
            'version' => 1,
        ]);
        $current = DB::table('whiteboard_snapshots')
            ->where('whiteboard_id', $whiteboardId)
            ->where('slot', 'current')
            ->first();
        $this->assertSame(2, (int) $current->version);
        $this->assertCount(2, json_decode($current->content, true, flags: JSON_THROW_ON_ERROR)['strokes']);

        $repeat = app(WhiteboardSnapshotter::class)->compact($whiteboardId);
        $this->assertSame(['state' => 'current', 'version' => 2, 'has_more' => false], $repeat);
        $this->assertDatabaseCount('whiteboard_snapshots', 2);
    }

    public function test_snapshot_after_clear_contains_only_visible_strokes(): void
    {
        [$whiteboardId, $userId] = $this->createWhiteboard();
        $this->insertStroke($whiteboardId, $userId, 1);
        DB::table('whiteboard_strokes')->insert([
            'whiteboard_id' => $whiteboardId,
            'user_id' => $userId,
            'operation_type' => 'clear',
            'client_clear_id' => (string) Str::uuid(),
            'version' => 2,
            'points' => null,
            'created_at' => now(),
        ]);
        $lastStrokeId = $this->insertStroke($whiteboardId, $userId, 3);
        DB::table('whiteboards')->where('id', $whiteboardId)->update(['version' => 3]);

        app(WhiteboardSnapshotter::class)->compact($whiteboardId);

        $current = DB::table('whiteboard_snapshots')
            ->where('whiteboard_id', $whiteboardId)
            ->where('slot', 'current')
            ->first();
        $content = json_decode($current->content, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(2, $content['last_clear_version']);
        $this->assertSame($lastStrokeId, $content['strokes'][0]['client_stroke_id']);
        $this->assertCount(1, $content['strokes']);
    }

    public function test_changes_uses_current_snapshot_as_baseline_then_returns_later_operations(): void
    {
        [$whiteboardId, $userId] = $this->createWhiteboard();
        $firstId = $this->insertStroke($whiteboardId, $userId, 1);
        $secondId = $this->insertStroke($whiteboardId, $userId, 2);
        DB::table('whiteboards')->where('id', $whiteboardId)->update(['version' => 2]);
        app(WhiteboardSnapshotter::class)->compact($whiteboardId);

        $thirdId = $this->insertStroke($whiteboardId, $userId, 3);
        DB::table('whiteboards')->where('id', $whiteboardId)->update(['version' => 3]);
        $token = User::findOrFail($userId)->createToken('snapshot-reader')->plainTextToken;

        $response = $this->withToken($token)
            ->getJson("/api/v1/whiteboards/{$whiteboardId}/changes?after_version=0")
            ->assertOk()
            ->assertJsonPath('data.snapshot.version', 2)
            ->assertJsonPath('data.current_version', 3)
            ->assertJsonPath('data.changes.0.version', 3);

        $this->assertSame([
            ['client_stroke_id' => $firstId, 'version' => 1, 'points' => [['x' => 0.2, 'y' => 0.4]]],
            ['client_stroke_id' => $secondId, 'version' => 2, 'points' => [['x' => 0.2, 'y' => 0.4]]],
        ], $response->json('data.snapshot.strokes'));
        $this->assertSame($thirdId, $response->json('data.changes.0.client_stroke_id'));
    }

    public function test_stale_snapshot_is_not_returned_when_a_later_clear_exists(): void
    {
        [$whiteboardId, $userId] = $this->createWhiteboard();
        $oldStrokeId = $this->insertStroke($whiteboardId, $userId, 1);
        DB::table('whiteboards')->where('id', $whiteboardId)->update(['version' => 1]);
        app(WhiteboardSnapshotter::class)->compact($whiteboardId);
        DB::table('whiteboard_strokes')->insert([
            'whiteboard_id' => $whiteboardId,
            'user_id' => $userId,
            'operation_type' => 'clear',
            'client_clear_id' => (string) Str::uuid(),
            'version' => 2,
            'points' => null,
            'created_at' => now(),
        ]);
        $newStrokeId = $this->insertStroke($whiteboardId, $userId, 3);
        DB::table('whiteboards')->where('id', $whiteboardId)->update(['version' => 3]);
        $token = User::findOrFail($userId)->createToken('clear-reader')->plainTextToken;

        $response = $this->withToken($token)
            ->getJson("/api/v1/whiteboards/{$whiteboardId}/changes?after_version=0")
            ->assertOk();

        $this->assertNull($response->json('data.snapshot'));
        $changes = $response->json('data.changes');
        $this->assertSame('clear', $changes[0]['type']);
        $this->assertSame($newStrokeId, $changes[1]['client_stroke_id']);
        $this->assertNotSame($oldStrokeId, $changes[1]['client_stroke_id']);
    }

    public function test_current_snapshot_after_clear_recovers_without_pre_clear_points(): void
    {
        [$whiteboardId, $userId] = $this->createWhiteboard();
        $oldStrokeId = $this->insertStroke($whiteboardId, $userId, 1);
        DB::table('whiteboard_strokes')->insert([
            'whiteboard_id' => $whiteboardId,
            'user_id' => $userId,
            'operation_type' => 'clear',
            'client_clear_id' => (string) Str::uuid(),
            'version' => 2,
            'points' => null,
            'created_at' => now(),
        ]);
        $newStrokeId = $this->insertStroke($whiteboardId, $userId, 3);
        DB::table('whiteboards')->where('id', $whiteboardId)->update(['version' => 3]);
        app(WhiteboardSnapshotter::class)->compact($whiteboardId);
        $token = User::findOrFail($userId)->createToken('post-clear-reader')->plainTextToken;

        $response = $this->withToken($token)
            ->getJson("/api/v1/whiteboards/{$whiteboardId}/changes?after_version=0")
            ->assertOk()
            ->assertJsonPath('data.snapshot.version', 3)
            ->assertJsonPath('data.snapshot.last_clear_version', 2)
            ->assertJsonCount(1, 'data.snapshot.strokes');

        $this->assertSame($newStrokeId, $response->json('data.snapshot.strokes.0.client_stroke_id'));
        $this->assertNotSame($oldStrokeId, $response->json('data.snapshot.strokes.0.client_stroke_id'));
        $this->assertSame([], $response->json('data.changes'));
    }

    public function test_compaction_processes_a_bounded_page_and_continues_from_its_cursor(): void
    {
        [$whiteboardId, $userId] = $this->createWhiteboard();
        $now = now();
        $operations = [];
        for ($version = 1; $version <= 1001; $version++) {
            $operations[] = [
                'whiteboard_id' => $whiteboardId,
                'user_id' => $userId,
                'operation_type' => 'stroke',
                'client_stroke_id' => (string) Str::uuid(),
                'version' => $version,
                'points' => json_encode([['x' => 0.2, 'y' => 0.4]], JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ];
        }
        foreach (array_chunk($operations, 200) as $chunk) {
            DB::table('whiteboard_strokes')->insert($chunk);
        }
        DB::table('whiteboards')->where('id', $whiteboardId)->update(['version' => 1001]);

        $first = app(WhiteboardSnapshotter::class)->compact($whiteboardId);
        $this->assertSame(['state' => 'snapshotted', 'version' => 1000, 'has_more' => true], $first);
        $second = app(WhiteboardSnapshotter::class)->compact($whiteboardId);
        $this->assertSame(['state' => 'snapshotted', 'version' => 1001, 'has_more' => false], $second);
    }

    public function test_compaction_refuses_a_gap_without_saving_partial_snapshot(): void
    {
        [$whiteboardId, $userId] = $this->createWhiteboard();
        $this->insertStroke($whiteboardId, $userId, 2);
        DB::table('whiteboards')->where('id', $whiteboardId)->update(['version' => 2]);

        try {
            app(WhiteboardSnapshotter::class)->compact($whiteboardId);
            $this->fail('Se esperaba el rechazo del historial con hueco.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('hueco', $exception->getMessage());
        }

        $this->assertDatabaseCount('whiteboard_snapshots', 0);
    }

    public function test_discovery_queues_only_whiteboards_behind_their_current_snapshot(): void
    {
        [$currentWhiteboardId, $userId] = $this->createWhiteboard();
        $this->insertStroke($currentWhiteboardId, $userId, 1);
        DB::table('whiteboards')->where('id', $currentWhiteboardId)->update(['version' => 1]);
        DB::table('whiteboard_snapshots')->insert([
            'whiteboard_id' => $currentWhiteboardId,
            'slot' => 'current',
            'version' => 1,
            'content' => json_encode(['last_clear_version' => null, 'strokes' => []], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        [$dirtyWhiteboardId] = $this->createWhiteboard();
        DB::table('whiteboards')->where('id', $dirtyWhiteboardId)->update(['version' => 1]);
        [$closedWhiteboardId] = $this->createWhiteboard();
        DB::table('whiteboards')->where('id', $closedWhiteboardId)->update(['version' => 1]);
        DB::table('classroom_sessions')
            ->whereIn('id', DB::table('whiteboards')->select('classroom_session_id')->where('id', $closedWhiteboardId))
            ->update(['status' => 'closed', 'active_slot' => null, 'closed_at' => now()]);
        Queue::fake([CompactWhiteboard::class]);

        (new DiscoverDirtyWhiteboards)->handle();

        Queue::assertPushed(CompactWhiteboard::class, function (CompactWhiteboard $job) use ($dirtyWhiteboardId): bool {
            return $job->whiteboardId === $dirtyWhiteboardId;
        });
        Queue::assertPushedTimes(CompactWhiteboard::class, 2);
    }

    public function test_retention_redacts_only_old_strokes_covered_by_previous_snapshot(): void
    {
        [$whiteboardId, $userId] = $this->createWhiteboard();
        foreach ([1, 2, 3] as $version) {
            $this->insertStroke($whiteboardId, $userId, $version);
        }
        DB::table('whiteboards')->where('id', $whiteboardId)->update(['version' => 3]);
        $old = now()->subDays(8);
        DB::table('whiteboard_strokes')->where('whiteboard_id', $whiteboardId)->update(['created_at' => $old]);
        $content = json_encode([
            'last_clear_version' => null,
            'strokes' => [
                ['client_stroke_id' => DB::table('whiteboard_strokes')->where('whiteboard_id', $whiteboardId)->where('version', 1)->value('client_stroke_id'), 'version' => 1, 'points' => [['x' => 0.2, 'y' => 0.4]]],
                ['client_stroke_id' => DB::table('whiteboard_strokes')->where('whiteboard_id', $whiteboardId)->where('version', 2)->value('client_stroke_id'), 'version' => 2, 'points' => [['x' => 0.2, 'y' => 0.4]]],
                ['client_stroke_id' => DB::table('whiteboard_strokes')->where('whiteboard_id', $whiteboardId)->where('version', 3)->value('client_stroke_id'), 'version' => 3, 'points' => [['x' => 0.2, 'y' => 0.4]]],
            ],
        ], JSON_THROW_ON_ERROR);
        DB::table('whiteboard_snapshots')->insert([
            ['whiteboard_id' => $whiteboardId, 'slot' => 'previous', 'version' => 2, 'content' => json_encode(['last_clear_version' => null, 'strokes' => array_slice(json_decode($content, true, flags: JSON_THROW_ON_ERROR)['strokes'], 0, 2)], JSON_THROW_ON_ERROR), 'created_at' => $old, 'updated_at' => now()],
            ['whiteboard_id' => $whiteboardId, 'slot' => 'current', 'version' => 3, 'content' => $content, 'created_at' => $old, 'updated_at' => now()],
        ]);

        (new PruneWhiteboardHistory)->handle();

        $this->assertDatabaseHas('whiteboard_strokes', ['whiteboard_id' => $whiteboardId, 'version' => 1, 'points' => null]);
        $this->assertDatabaseHas('whiteboard_strokes', ['whiteboard_id' => $whiteboardId, 'version' => 2, 'points' => null]);
        $this->assertDatabaseHas('whiteboard_strokes', ['whiteboard_id' => $whiteboardId, 'version' => 3]);
        $this->assertNotNull(DB::table('whiteboard_strokes')->where('whiteboard_id', $whiteboardId)->where('version', 1)->value('payload_hash'));
        $this->assertNotNull(DB::table('whiteboard_strokes')->where('whiteboard_id', $whiteboardId)->where('version', 2)->value('payload_hash'));
        $this->assertNotNull(DB::table('whiteboard_strokes')->where('whiteboard_id', $whiteboardId)->where('version', 3)->value('points'));

        DB::table('whiteboard_snapshots')->where('whiteboard_id', $whiteboardId)->where('slot', 'current')->delete();
        $restored = app(WhiteboardSnapshotter::class)->compact($whiteboardId);
        $this->assertSame(['state' => 'snapshotted', 'version' => 3, 'has_more' => false], $restored);
        $restoredContent = json_decode(DB::table('whiteboard_snapshots')->where('whiteboard_id', $whiteboardId)->where('slot', 'current')->value('content'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(3, $restoredContent['strokes']);
    }

    public function test_closed_history_is_purged_after_thirty_days_only_with_a_complete_final_snapshot(): void
    {
        [$purgeBoardId, $purgeUserId] = $this->createWhiteboard();
        $this->insertStroke($purgeBoardId, $purgeUserId, 1);
        DB::table('whiteboards')->where('id', $purgeBoardId)->update(['version' => 1]);
        app(WhiteboardSnapshotter::class)->compact($purgeBoardId);
        $closedAt = now()->subDays(31);
        DB::table('classroom_sessions')->where('id', function ($query) use ($purgeBoardId): void {
            $query->select('classroom_session_id')->from('whiteboards')->where('id', $purgeBoardId);
        })->update(['status' => 'closed', 'active_slot' => null, 'closed_at' => $closedAt]);
        [$keepBoardId, $keepUserId] = $this->createWhiteboard();
        $this->insertStroke($keepBoardId, $keepUserId, 1);
        DB::table('whiteboards')->where('id', $keepBoardId)->update(['version' => 1]);
        DB::table('classroom_sessions')->where('id', function ($query) use ($keepBoardId): void {
            $query->select('classroom_session_id')->from('whiteboards')->where('id', $keepBoardId);
        })->update(['status' => 'closed', 'active_slot' => null, 'closed_at' => $closedAt]);
        Queue::fake([CompactWhiteboard::class]);

        (new PruneWhiteboardHistory)->handle();

        $this->assertDatabaseMissing('whiteboard_strokes', ['whiteboard_id' => $purgeBoardId]);
        $this->assertDatabaseMissing('whiteboard_snapshots', ['whiteboard_id' => $purgeBoardId]);
        $this->assertDatabaseHas('whiteboards', ['id' => $purgeBoardId, 'version' => 1]);
        $this->assertDatabaseHas('whiteboard_strokes', ['whiteboard_id' => $keepBoardId, 'version' => 1]);
        Queue::assertPushed(CompactWhiteboard::class, fn (CompactWhiteboard $job): bool => $job->whiteboardId === $keepBoardId);
    }

    public function test_health_report_logs_stale_snapshots_and_old_or_failed_jobs(): void
    {
        [$whiteboardId, $userId] = $this->createWhiteboard();
        $this->insertStroke($whiteboardId, $userId, 1);
        DB::table('whiteboards')->where('id', $whiteboardId)->update([
            'version' => 1,
            'updated_at' => now()->subSeconds(45),
        ]);
        DB::table('whiteboard_snapshots')->insert([
            'whiteboard_id' => $whiteboardId,
            'slot' => 'current',
            'version' => 0,
            'content' => json_encode(['last_clear_version' => null, 'strokes' => []], JSON_THROW_ON_ERROR),
            'created_at' => now()->subMinutes(1),
            'updated_at' => now()->subMinutes(1),
        ]);
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => json_encode(['displayName' => CompactWhiteboard::class], JSON_THROW_ON_ERROR),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->subSeconds(45)->timestamp,
            'created_at' => now()->subSeconds(45)->timestamp,
        ]);
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode(['displayName' => CompactWhiteboard::class], JSON_THROW_ON_ERROR),
            'exception' => 'Synthetic test failure',
            'failed_at' => now(),
        ]);
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $message === 'Pizarrones con snapshot atrasado o Jobs pendientes/fallidos.'
                && $context['stale_boards'] === 1
                && $context['max_snapshot_lag_seconds'] >= 30
                && $context['pending_jobs'] === 1
                && $context['oldest_pending_seconds'] >= 30
                && $context['failed_jobs'] === 1);

        $report = app(WhiteboardSnapshotHealth::class)->report();

        $this->assertSame(1, $report['stale_boards']);
        $this->assertGreaterThanOrEqual(30, $report['max_snapshot_lag_seconds']);
        $this->assertSame(1, $report['pending_jobs']);
        $this->assertGreaterThanOrEqual(30, $report['oldest_pending_seconds']);
        $this->assertSame(1, $report['failed_jobs']);
        $this->assertTrue($report['warning']);
    }

    /** @return array{0: int, 1: int} */
    private function createWhiteboard(): array
    {
        $user = User::factory()->create();
        $now = now();
        $classroomId = DB::table('classrooms')->insertGetId([
            'name' => 'Sala T09',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('classroom_memberships')->insert([
            'classroom_id' => $classroomId,
            'user_id' => $user->id,
            'role' => 'instructor',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $sessionId = DB::table('classroom_sessions')->insertGetId([
            'classroom_id' => $classroomId,
            'status' => 'open',
            'active_slot' => 1,
            'opened_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('session_participations')->insert([
            'classroom_session_id' => $sessionId,
            'user_id' => $user->id,
            'joined_at' => $now,
            'left_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $whiteboardId = DB::table('whiteboards')->insertGetId([
            'classroom_session_id' => $sessionId,
            'version' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [$whiteboardId, $user->id];
    }

    private function insertStroke(int $whiteboardId, int $userId, int $version): string
    {
        $strokeId = (string) Str::uuid();
        DB::table('whiteboard_strokes')->insert([
            'whiteboard_id' => $whiteboardId,
            'user_id' => $userId,
            'operation_type' => 'stroke',
            'client_stroke_id' => $strokeId,
            'payload_hash' => hash('sha256', json_encode([['x' => 0.2, 'y' => 0.4]], JSON_THROW_ON_ERROR)),
            'version' => $version,
            'points' => json_encode([['x' => 0.2, 'y' => 0.4]], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);

        return $strokeId;
    }
}
