<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Transport — per-school tenant database.
 *
 * The tenant `vehicles` and `vehicle_maintenance` tables were created with a
 * slimmer shape (registration_number, serviced_at) than the columns the Vehicle
 * and VehicleMaintenance models and the transport screens use (plate_number, type,
 * driver, service_date, odometer...). Adding a vehicle therefore failed in every
 * tenant database. This brings the tenant tables in line with the central schema.
 *
 * Nothing is dropped: registration_number and serviced_at stay (now nullable) and
 * are copied into the new columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            if (! Schema::hasColumn('vehicles', 'plate_number')) {
                $table->string('plate_number')->nullable()->unique();
            }
            foreach ([
                'year' => fn () => $table->unsignedSmallInteger('year')->nullable(),
                'type' => fn () => $table->string('type', 20)->default('bus'),
                'color' => fn () => $table->string('color')->nullable(),
                'driver_name' => fn () => $table->string('driver_name')->nullable(),
                'driver_phone' => fn () => $table->string('driver_phone')->nullable(),
                'notes' => fn () => $table->text('notes')->nullable(),
            ] as $column => $add) {
                if (! Schema::hasColumn('vehicles', $column)) {
                    $add();
                }
            }
        });

        DB::table('vehicles')->whereNull('plate_number')->update(['plate_number' => DB::raw('registration_number')]);

        // New vehicles are keyed by plate_number, so the old column must not block inserts.
        Schema::table('vehicles', function (Blueprint $table) {
            $table->string('registration_number')->nullable()->change();
        });

        Schema::table('vehicle_maintenance', function (Blueprint $table) {
            foreach ([
                'type' => fn () => $table->string('type', 20)->default('service'),
                'service_date' => fn () => $table->date('service_date')->nullable(),
                'next_service_date' => fn () => $table->date('next_service_date')->nullable(),
                'odometer_km' => fn () => $table->unsignedInteger('odometer_km')->nullable(),
                'notes' => fn () => $table->text('notes')->nullable(),
                'recorded_by' => fn () => $table->unsignedBigInteger('recorded_by')->nullable(),
            ] as $column => $add) {
                if (! Schema::hasColumn('vehicle_maintenance', $column)) {
                    $add();
                }
            }
        });

        DB::table('vehicle_maintenance')->whereNull('service_date')->update(['service_date' => DB::raw('serviced_at')]);

        Schema::table('vehicle_maintenance', function (Blueprint $table) {
            $table->date('serviced_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Additive and data-preserving; nothing to undo safely.
    }
};
