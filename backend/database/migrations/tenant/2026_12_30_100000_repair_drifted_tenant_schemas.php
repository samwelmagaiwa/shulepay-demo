<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Repairs school databases provisioned from an earlier version of the tenant base migration.
 *
 * That base file (2026_09_17_000002) was edited after schools had already run it, so those schools
 * never received the changes: transport subscriptions had only `vehicle_route_id`, pupils lacked
 * their address and health columns and still required the long-gone `name` / `admission_number`,
 * guardians' links could lack `relation` / `receives_sms`. Never edit a migration that has run;
 * add a new one like this.
 *
 * Every step checks first, so this is a no-op on a freshly provisioned school and safe to run
 * again after a partial failure (DDL is not transactional). Nothing is dropped and no existing
 * value is overwritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->repairStudents();
        $this->repairGuardianLinks();
        $this->repairTransportSubscriptions();
        $this->repairOtherColumns();
    }

    public function down(): void
    {
        // Additive and data-preserving; nothing to undo safely.
    }

    private function repairStudents(): void
    {
        $this->addMissing('students', [
            'birth_certificate_no', 'allergies', 'medical_conditions',
            'region', 'district', 'ward', 'street', 'place',
        ], fn (Blueprint $table, string $column) => $table->string($column)->nullable());

        // Carry over what the old columns held. The originals stay.
        foreach (['birth_certificate_number' => 'birth_certificate_no', 'medical_notes' => 'medical_conditions'] as $old => $new) {
            if (Schema::hasColumn('students', $old)) {
                DB::table('students')->whereNull($new)->whereNotNull($old)->update([$new => DB::raw("LEFT(`{$old}`, 255)")]);
            }
        }

        // The application writes first_name / last_name here and the admission number on the
        // enrolment, so these leftovers must not block a new pupil.
        foreach (['name', 'admission_number'] as $column) {
            if (Schema::hasColumn('students', $column)) {
                Schema::table('students', fn (Blueprint $table) => $table->string($column)->nullable()->change());
            }
        }
    }

    private function repairGuardianLinks(): void
    {
        $this->addMissing('guardian_student', ['relation'], fn (Blueprint $table, string $column) => $table->string($column)->nullable());
        $this->addMissing('guardian_student', ['receives_sms'], fn (Blueprint $table, string $column) => $table->boolean($column)->default(true));
    }

    private function repairTransportSubscriptions(): void
    {
        $table = 'student_transport_subscriptions';

        $this->addMissing($table, ['vehicle_id'], fn (Blueprint $t, string $c) => $t->foreignId($c)->nullable()->constrained('vehicles')->cascadeOnDelete());
        $this->addMissing($table, ['route_id'], fn (Blueprint $t, string $c) => $t->foreignId($c)->nullable()->constrained('vehicle_routes')->nullOnDelete());
        $this->addMissing($table, ['direction'], fn (Blueprint $t, string $c) => $t->string($c)->nullable()->default('both'));
        $this->addMissing($table, ['is_active'], function (Blueprint $t, string $c) {
            $t->boolean($c)->default(true);
        });

        if (! Schema::hasColumn($table, 'vehicle_route_id')) {
            return;
        }

        Schema::table($table, fn (Blueprint $t) => $t->unsignedBigInteger('vehicle_route_id')->nullable()->change());

        DB::table($table)->whereNull('route_id')->update(['route_id' => DB::raw('vehicle_route_id')]);
        DB::statement("UPDATE {$table} s JOIN vehicle_routes r ON r.id = s.route_id SET s.vehicle_id = r.vehicle_id WHERE s.vehicle_id IS NULL");
        if (Schema::hasColumn($table, 'status')) {
            DB::table($table)->where('status', '!=', 'active')->update(['is_active' => false]);
        }
    }

    private function repairOtherColumns(): void
    {
        // A refund can be against an invoice with no single payment (as in the central schema).
        Schema::table('refunds', fn (Blueprint $table) => $table->unsignedBigInteger('payment_id')->nullable()->change());

        Schema::table('enrollments', fn (Blueprint $table) => $table
            ->enum('status', ['active', 'inactive', 'transferred', 'completed', 'dropped'])->default('active')->change());

        // Stock is counted in fractions (2.5 kg); a whole-number column silently rounded it.
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->decimal('quantity', 10, 2)->default(0)->change();
            $table->decimal('reorder_level', 10, 2)->default(0)->change();
        });
    }

    /** @param array<int, string> $columns */
    private function addMissing(string $table, array $columns, Closure $definition): void
    {
        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                Schema::table($table, fn (Blueprint $blueprint) => $definition($blueprint, $column));
            }
        }
    }
};
