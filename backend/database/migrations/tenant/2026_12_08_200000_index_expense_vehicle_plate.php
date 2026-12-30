<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->index('vehicle_plate');
        });

        // Normalize existing plate values to uppercase so lookups are consistent
        DB::statement('UPDATE expenses SET vehicle_plate = UPPER(vehicle_plate) WHERE vehicle_plate IS NOT NULL AND vehicle_plate != UPPER(vehicle_plate)');
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropIndex(['vehicle_plate']);
        });
    }
};
