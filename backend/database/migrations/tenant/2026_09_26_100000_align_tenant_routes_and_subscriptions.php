<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Transport — per-school tenant database, part two (vehicles and maintenance were
 * aligned in 2026_09_25_100000).
 *
 * The tenant `vehicle_routes` table was created as "a fare on one vehicle"
 * (vehicle_id required, fee_cents, no start/end point) and
 * `student_transport_subscriptions` required an academic year and had no
 * start_date or notes. The models and transport screens use the central shape:
 * a route is a school-wide path with start/end points and a monthly fare, and a
 * subscription starts on a date. Adding a route or subscribing a pupil therefore
 * failed in every tenant database.
 *
 * Additive and data-preserving: old columns stay (now optional) and are copied
 * into their replacements.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicle_routes', function (Blueprint $table) {
            foreach ([
                'start_point' => fn () => $table->string('start_point')->nullable(),
                'end_point' => fn () => $table->string('end_point')->nullable(),
                'distance_km' => fn () => $table->decimal('distance_km', 5, 2)->nullable(),
                'estimated_minutes' => fn () => $table->integer('estimated_minutes')->nullable(),
                'monthly_fare_cents' => fn () => $table->unsignedBigInteger('monthly_fare_cents')->default(0),
            ] as $column => $add) {
                if (! Schema::hasColumn('vehicle_routes', $column)) {
                    $add();
                }
            }
        });

        DB::table('vehicle_routes')->update(['monthly_fare_cents' => DB::raw('fee_cents')]);

        // A route is no longer tied to one vehicle.
        Schema::table('vehicle_routes', function (Blueprint $table) {
            $table->unsignedBigInteger('vehicle_id')->nullable()->change();
            $table->text('description')->nullable()->change();
        });

        Schema::table('student_transport_subscriptions', function (Blueprint $table) {
            foreach ([
                'start_date' => fn () => $table->date('start_date')->nullable(),
                'end_date' => fn () => $table->date('end_date')->nullable(),
                'notes' => fn () => $table->text('notes')->nullable(),
            ] as $column => $add) {
                if (! Schema::hasColumn('student_transport_subscriptions', $column)) {
                    $add();
                }
            }
        });

        DB::table('student_transport_subscriptions')->whereNull('start_date')->update(['start_date' => DB::raw('DATE(created_at)')]);

        Schema::table('student_transport_subscriptions', function (Blueprint $table) {
            $table->unsignedBigInteger('academic_year_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Additive and data-preserving; nothing to undo safely.
    }
};
