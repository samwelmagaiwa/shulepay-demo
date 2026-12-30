<?php

// Second half of the tenant schema alignment: attendance, the dashboard lock, the
// fixed-asset registers, student drafts / identifications, class-subject teachers and
// OTP codes. See 2026_10_08_100000_align_tenant_finance_schema for the approach —
// additive only, legacy columns kept, legacy data copied into the new columns.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function add(string $table, string $column, callable $define): void
    {
        if (Schema::hasTable($table) && ! Schema::hasColumn($table, $column)) {
            Schema::table($table, fn (Blueprint $t) => $define($t));
        }
    }

    private function relax(string $table, string $column, callable $define): void
    {
        if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
            Schema::table($table, fn (Blueprint $t) => $define($t));
        }
    }

    private function copy(string $table, string $from, string $to): void
    {
        if (Schema::hasTable($table) && Schema::hasColumn($table, $from) && Schema::hasColumn($table, $to)) {
            DB::table($table)->whereNull($to)->whereNotNull($from)->update([$to => DB::raw("`{$from}`")]);
        }
    }

    private function dropForeignIfExists(string $table, string $column): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }
        $constraint = "{$table}_{$column}_foreign";
        $exists = DB::selectOne(
            "SELECT COUNT(*) AS c FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = 'FOREIGN KEY'",
            [$table, $constraint]
        );
        if ($exists && (int) $exists->c > 0) {
            Schema::table($table, fn (Blueprint $t) => $t->dropForeign($constraint));
        }
    }

    public function up(): void
    {
        // Users authenticate centrally, so a school's owner / teachers / superadmin do not
        // necessarily have a row in the tenant's own `users` table (a freshly provisioned
        // school has none of its central users there). These NOT NULL columns identify the
        // acting central user, so a foreign key to the tenant users table made every write
        // by a central identity fail. Same reasoning as 2026_09_22_000004_drop_audit_logs_user_fk.
        foreach (['dashboard_locks', 'otp_codes', 'stationary_requests', 'teacher_assignments', 'user_school_access'] as $table) {
            $this->dropForeignIfExists($table, 'user_id');
        }

        // attendances — the model and the register UI use `remarks`; older tenant
        // schemas called it `note` (some schools already have both).
        $this->add('attendances', 'remarks', fn ($t) => $t->text('remarks')->nullable());
        $this->copy('attendances', 'note', 'remarks');

        // dashboard_locks — the owner's privacy PIN.
        $this->add('dashboard_locks', 'code_hash', fn ($t) => $t->string('code_hash')->nullable());
        $this->add('dashboard_locks', 'locked_at', fn ($t) => $t->timestamp('locked_at')->nullable());

        // assets
        $this->add('assets', 'quantity', fn ($t) => $t->unsignedInteger('quantity')->default(1));
        $this->add('assets', 'serial_no', fn ($t) => $t->string('serial_no')->nullable());
        $this->add('assets', 'photo', fn ($t) => $t->string('photo')->nullable());
        $this->add('assets', 'accumulated_depreciation_cents', fn ($t) => $t->unsignedBigInteger('accumulated_depreciation_cents')->default(0));
        $this->add('assets', 'warranty_expiry', fn ($t) => $t->date('warranty_expiry')->nullable());
        $this->add('assets', 'disposal_date', fn ($t) => $t->date('disposal_date')->nullable());
        $this->add('assets', 'disposal_value_cents', fn ($t) => $t->unsignedBigInteger('disposal_value_cents')->default(0));
        $this->add('assets', 'disposal_reason', fn ($t) => $t->text('disposal_reason')->nullable());
        $this->copy('assets', 'serial_number', 'serial_no');

        // inventory_items — the fixed-asset register lives here (type = fixed_asset).
        $this->add('inventory_items', 'asset_tag', fn ($t) => $t->string('asset_tag', 30)->nullable());
        $this->add('inventory_items', 'category_id', fn ($t) => $t->unsignedBigInteger('category_id')->nullable());
        $this->add('inventory_items', 'description', fn ($t) => $t->text('description')->nullable());
        $this->add('inventory_items', 'location', fn ($t) => $t->string('location')->nullable());
        $this->add('inventory_items', 'notes', fn ($t) => $t->text('notes')->nullable());
        $this->add('inventory_items', 'serial_no', fn ($t) => $t->string('serial_no')->nullable());
        $this->add('inventory_items', 'photo', fn ($t) => $t->string('photo')->nullable());
        $this->add('inventory_items', 'condition', fn ($t) => $t->string('condition')->nullable());
        $this->add('inventory_items', 'status', fn ($t) => $t->string('status')->nullable());
        $this->add('inventory_items', 'purchase_cost_cents', fn ($t) => $t->unsignedBigInteger('purchase_cost_cents')->default(0));
        $this->add('inventory_items', 'purchase_date', fn ($t) => $t->date('purchase_date')->nullable());
        $this->add('inventory_items', 'supplier_name', fn ($t) => $t->string('supplier_name')->nullable());
        $this->add('inventory_items', 'invoice_no', fn ($t) => $t->string('invoice_no')->nullable());
        $this->add('inventory_items', 'funding_source', fn ($t) => $t->string('funding_source')->nullable());
        $this->add('inventory_items', 'depreciation_method', fn ($t) => $t->string('depreciation_method')->nullable());
        $this->add('inventory_items', 'useful_life_years', fn ($t) => $t->unsignedSmallInteger('useful_life_years')->nullable());
        $this->add('inventory_items', 'depreciation_rate', fn ($t) => $t->decimal('depreciation_rate', 5, 2)->nullable());
        $this->add('inventory_items', 'salvage_value_cents', fn ($t) => $t->unsignedBigInteger('salvage_value_cents')->default(0));
        $this->add('inventory_items', 'accumulated_depreciation_cents', fn ($t) => $t->unsignedBigInteger('accumulated_depreciation_cents')->default(0));
        $this->add('inventory_items', 'current_value_cents', fn ($t) => $t->unsignedBigInteger('current_value_cents')->default(0));
        $this->add('inventory_items', 'custodian', fn ($t) => $t->string('custodian')->nullable());
        $this->add('inventory_items', 'warranty_expiry', fn ($t) => $t->date('warranty_expiry')->nullable());
        $this->add('inventory_items', 'disposal_date', fn ($t) => $t->date('disposal_date')->nullable());
        $this->add('inventory_items', 'disposal_value_cents', fn ($t) => $t->unsignedBigInteger('disposal_value_cents')->default(0));
        $this->add('inventory_items', 'disposal_reason', fn ($t) => $t->text('disposal_reason')->nullable());
        $this->add('inventory_items', 'registered_by', fn ($t) => $t->unsignedBigInteger('registered_by')->nullable());
        $this->add('inventory_items', 'registered_at', fn ($t) => $t->timestamp('registered_at')->nullable());
        $this->add('inventory_transactions', 'issued_to_employee_id', fn ($t) => $t->unsignedBigInteger('issued_to_employee_id')->nullable());

        // student_drafts — the multi-step registration wizard saves its progress here.
        // The tenant table was an unused queue-style stub (data json / status / error).
        $draftCols = [
            'user_id' => fn ($t) => $t->unsignedBigInteger('user_id')->nullable(),
            'first_name' => fn ($t) => $t->string('first_name')->nullable(),
            'middle_name' => fn ($t) => $t->string('middle_name')->nullable(),
            'last_name' => fn ($t) => $t->string('last_name')->nullable(),
            'gender' => fn ($t) => $t->string('gender', 10)->nullable(),
            'date_of_birth' => fn ($t) => $t->date('date_of_birth')->nullable(),
            'birth_certificate_no' => fn ($t) => $t->string('birth_certificate_no')->nullable(),
            'nationality' => fn ($t) => $t->string('nationality')->nullable(),
            'photo' => fn ($t) => $t->string('photo')->nullable(),
            'blood_group' => fn ($t) => $t->string('blood_group')->nullable(),
            'allergies' => fn ($t) => $t->string('allergies')->nullable(),
            'medical_conditions' => fn ($t) => $t->text('medical_conditions')->nullable(),
            'address' => fn ($t) => $t->text('address')->nullable(),
            'religion' => fn ($t) => $t->string('religion')->nullable(),
            'region' => fn ($t) => $t->string('region')->nullable(),
            'district' => fn ($t) => $t->string('district')->nullable(),
            'ward' => fn ($t) => $t->string('ward')->nullable(),
            'street' => fn ($t) => $t->string('street')->nullable(),
            'school_class_id' => fn ($t) => $t->unsignedBigInteger('school_class_id')->nullable(),
            'academic_year_id' => fn ($t) => $t->unsignedBigInteger('academic_year_id')->nullable(),
            'term_id' => fn ($t) => $t->unsignedBigInteger('term_id')->nullable(),
            'enrollment_date' => fn ($t) => $t->date('enrollment_date')->nullable(),
            'previous_school' => fn ($t) => $t->string('previous_school')->nullable(),
            'notes' => fn ($t) => $t->text('notes')->nullable(),
            'identifications' => fn ($t) => $t->json('identifications')->nullable(),
            'guardians' => fn ($t) => $t->json('guardians')->nullable(),
            'total_tuition_fee_cents' => fn ($t) => $t->bigInteger('total_tuition_fee_cents')->nullable(),
            'discount_type' => fn ($t) => $t->string('discount_type')->nullable(),
            'discount_amount_cents' => fn ($t) => $t->bigInteger('discount_amount_cents')->nullable(),
            'opening_balance_cents' => fn ($t) => $t->bigInteger('opening_balance_cents')->nullable(),
            'generate_first_invoice' => fn ($t) => $t->boolean('generate_first_invoice')->default(false),
            'is_existing_student' => fn ($t) => $t->boolean('is_existing_student')->default(false),
            'migration_mode' => fn ($t) => $t->string('migration_mode', 20)->nullable(),
            'payment_history' => fn ($t) => $t->json('payment_history')->nullable(),
            'lumpsum_total_charged_cents' => fn ($t) => $t->bigInteger('lumpsum_total_charged_cents')->nullable(),
            'lumpsum_total_paid_cents' => fn ($t) => $t->bigInteger('lumpsum_total_paid_cents')->nullable(),
            'current_step' => fn ($t) => $t->unsignedTinyInteger('current_step')->default(1),
            'last_accessed_at' => fn ($t) => $t->timestamp('last_accessed_at')->nullable(),
            'deleted_at' => fn ($t) => $t->timestamp('deleted_at')->nullable(),
        ];
        foreach ($draftCols as $column => $define) {
            $this->add('student_drafts', $column, $define);
        }
        $this->relax('student_drafts', 'data', fn ($t) => $t->json('data')->nullable()->change());
        if (Schema::hasTable('student_drafts') && Schema::hasColumn('student_drafts', 'status')) {
            // `status` is the student's status in the wizard (active / transferred …), not
            // a queue state — "pending" is meaningless there.
            DB::statement("ALTER TABLE `student_drafts` MODIFY `status` VARCHAR(255) NOT NULL DEFAULT 'active'");
        }

        // student_identifications
        $this->add('student_identifications', 'expires_at', fn ($t) => $t->date('expires_at')->nullable());
        $this->add('student_identifications', 'is_primary', fn ($t) => $t->boolean('is_primary')->default(false));

        // class_subjects — the teacher assigned to teach a subject in a class.
        $this->add('class_subjects', 'employee_id', fn ($t) => $t->unsignedBigInteger('employee_id')->nullable());

        // school_classes — class capacity shown on the class setup screen.
        $this->add('school_classes', 'capacity', fn ($t) => $t->unsignedSmallInteger('capacity')->nullable());

        // otp_codes
        $this->add('otp_codes', 'used_at', fn ($t) => $t->timestamp('used_at')->nullable());
        $this->add('otp_codes', 'ip_address', fn ($t) => $t->string('ip_address', 45)->nullable());
    }

    public function down(): void
    {
        // Additive data-alignment migration — nothing to reverse.
    }
};
