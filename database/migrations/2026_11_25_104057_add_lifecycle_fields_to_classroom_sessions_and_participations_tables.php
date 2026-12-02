<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('classroom_sessions', function (Blueprint $table) {
            $table->string('status', 16)->default('closed');
            $table->unsignedTinyInteger('active_slot')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unique(['classroom_id', 'active_slot'], 'classroom_sessions_active_slot_unique');
        });

        Schema::table('session_participations', function (Blueprint $table) {
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->index(['classroom_session_id', 'left_at'], 'participations_session_presence_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('session_participations', function (Blueprint $table) {
            $table->dropIndex('participations_session_presence_index');
            $table->dropColumn(['joined_at', 'left_at']);
        });

        Schema::table('classroom_sessions', function (Blueprint $table) {
            $table->dropUnique('classroom_sessions_active_slot_unique');
            $table->dropColumn(['status', 'active_slot', 'opened_at', 'closed_at']);
        });
    }
};
