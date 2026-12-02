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
        Schema::table('whiteboard_leases', function (Blueprint $table) {
            $table->text('token_ciphertext')->nullable();
        });

        Schema::create('whiteboard_lease_queue', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whiteboard_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['whiteboard_id', 'user_id']);
            $table->index(['whiteboard_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whiteboard_lease_queue');

        Schema::table('whiteboard_leases', function (Blueprint $table) {
            $table->dropColumn('token_ciphertext');
        });
    }
};
