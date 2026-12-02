<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('classrooms', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('classroom_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('classroom_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->timestamps();
            $table->unique(['classroom_id', 'user_id']);
        });

        Schema::create('classroom_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('classroom_id')->constrained();
            $table->timestamps();
        });

        Schema::create('session_participations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('classroom_session_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->timestamps();
            $table->unique(['classroom_session_id', 'user_id']);
        });

        Schema::create('whiteboards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('classroom_session_id')->unique()->constrained();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whiteboards');
        Schema::dropIfExists('session_participations');
        Schema::dropIfExists('classroom_sessions');
        Schema::dropIfExists('classroom_memberships');
        Schema::dropIfExists('classrooms');
    }
};
