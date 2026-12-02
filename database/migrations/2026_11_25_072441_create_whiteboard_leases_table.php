<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whiteboard_leases', function (Blueprint $table) {
            $table->foreignId('whiteboard_id')->primary()->constrained();
            $table->foreignId('user_id')->nullable()->constrained();
            $table->string('token_hash', 64)->nullable();
            $table->unsignedBigInteger('generation')->default(0);
            $table->bigInteger('expires_at')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whiteboard_leases');
    }
};
