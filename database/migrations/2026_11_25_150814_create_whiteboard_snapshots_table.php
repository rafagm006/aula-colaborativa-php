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
        Schema::create('whiteboard_snapshots', function (Blueprint $table) {
            $table->foreignId('whiteboard_id')->constrained()->cascadeOnDelete();
            $table->enum('slot', ['current', 'previous']);
            $table->unsignedBigInteger('version');
            $table->json('content');
            $table->timestamps();
            $table->primary(['whiteboard_id', 'slot']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whiteboard_snapshots');
    }
};
