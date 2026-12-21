<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('received_attacks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('fleet_mission_id')->unique();
            $table->unsignedInteger('attacked_user_id');
            $table->unsignedInteger('attacker_user_id');
            $table->unsignedInteger('attacked_at');
            $table->index(['attacked_user_id', 'attacked_at']);
            $table->foreign('attacked_user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('attacker_user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('received_attacks');
    }
};
