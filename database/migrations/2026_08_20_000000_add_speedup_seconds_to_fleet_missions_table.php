<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('fleet_missions', function (Blueprint $table) {
            $table->unsignedInteger('speedup_seconds')->default(0)->after('time_arrival');
        });
    }

    public function down(): void
    {
        Schema::table('fleet_missions', function (Blueprint $table) {
            $table->dropColumn('speedup_seconds');
        });
    }
};
