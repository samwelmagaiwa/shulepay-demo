<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->index('vehicle_plate');
        });

        DB::statement('UPDATE expenses SET vehicle_plate = UPPER(vehicle_plate) WHERE vehicle_plate IS NOT NULL AND vehicle_plate != UPPER(vehicle_plate)');
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropIndex(['vehicle_plate']);
        });
    }
};
