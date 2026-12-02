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
        Schema::table('whiteboards', function (Blueprint $table): void {
            $table->unsignedBigInteger('version')->default(0);
        });

        Schema::create('whiteboard_strokes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('whiteboard_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('operation_type', 16)->default('stroke');
            $table->uuid('client_stroke_id')->nullable();
            $table->uuid('client_clear_id')->nullable();
            $table->unsignedBigInteger('version');
            $table->json('points')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['whiteboard_id', 'user_id', 'client_stroke_id'], 'whiteboard_strokes_client_id_unique');
            $table->unique(['whiteboard_id', 'user_id', 'client_clear_id'], 'whiteboard_clears_client_id_unique');
            $table->unique(['whiteboard_id', 'version'], 'whiteboard_strokes_version_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('whiteboard_strokes')->exists()) {
            throw new RuntimeException('No se puede revertir el log mientras contenga trazos.');
        }

        Schema::dropIfExists('whiteboard_strokes');
        Schema::table('whiteboards', function (Blueprint $table): void {
            $table->dropColumn('version');
        });
    }
};
