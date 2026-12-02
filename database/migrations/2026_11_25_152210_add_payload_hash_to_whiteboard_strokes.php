<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('whiteboard_strokes', function (Blueprint $table): void {
            $table->char('payload_hash', 64)->nullable()->after('points');
        });

        DB::table('whiteboard_strokes')
            ->where('operation_type', 'stroke')
            ->whereNotNull('points')
            ->orderBy('id')
            ->chunkById(500, function ($strokes): void {
                foreach ($strokes as $stroke) {
                    $points = is_string($stroke->points)
                        ? json_decode($stroke->points, true, flags: JSON_THROW_ON_ERROR)
                        : $stroke->points;
                    $normalizedPoints = array_map(
                        static fn (array $point): array => ['x' => (float) $point['x'], 'y' => (float) $point['y']],
                        $points,
                    );

                    DB::table('whiteboard_strokes')
                        ->where('id', $stroke->id)
                        ->update(['payload_hash' => hash('sha256', json_encode($normalizedPoints, JSON_THROW_ON_ERROR))]);
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('whiteboard_strokes', function (Blueprint $table): void {
            $table->dropColumn('payload_hash');
        });
    }
};
