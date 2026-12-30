<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fee structures — per-school tenant database.
 *
 * The tenant `fee_structures` table predates full-tuition/installment billing:
 * it has no `term_id` (a fee structure applied to a whole year, not one term),
 * no `is_active`, `fee_mode`, `full_tuition_cents`, `installments_count` or
 * `installment_number`. The FeeStructure model and every billing path
 * (FeeStructureController, InvoiceGenerator, StudentRegistrationService) use the
 * central shape, so creating — or even looking up — a fee structure failed in
 * every tenant database.
 *
 * Additive and data-preserving: `tuition_mode` and `is_default` are kept (now
 * unused by the app).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fee_structures', function (Blueprint $table) {
            if (! Schema::hasColumn('fee_structures', 'term_id')) {
                // Nullable: existing rows (created per year, not per term) have none.
                $table->foreignId('term_id')->nullable()->after('academic_year_id')->constrained()->nullOnDelete();
            }
            if (! Schema::hasColumn('fee_structures', 'is_active')) {
                $table->boolean('is_active')->default(true)->after('name');
            }
            if (! Schema::hasColumn('fee_structures', 'fee_mode')) {
                $table->string('fee_mode')->default('per_term')->after('is_active');
            }
            if (! Schema::hasColumn('fee_structures', 'full_tuition_cents')) {
                $table->unsignedBigInteger('full_tuition_cents')->nullable()->after('fee_mode');
            }
            if (! Schema::hasColumn('fee_structures', 'installments_count')) {
                $table->unsignedTinyInteger('installments_count')->nullable()->after('full_tuition_cents');
            }
            if (! Schema::hasColumn('fee_structures', 'installment_number')) {
                $table->unsignedTinyInteger('installment_number')->nullable()->after('installments_count');
            }
        });

        // fee_items: same generation gap — FeeStructure::feeItems() orders by sort_order,
        // and the model/UI also carry a category, neither of which the tenant table has.
        Schema::table('fee_items', function (Blueprint $table) {
            if (! Schema::hasColumn('fee_items', 'category')) {
                $table->string('category')->default('nyingine')->after('name');
            }
            if (! Schema::hasColumn('fee_items', 'sort_order')) {
                $table->unsignedSmallInteger('sort_order')->default(0)->after('is_optional');
            }
        });
    }

    public function down(): void
    {
        // Additive and data-preserving; nothing to undo safely.
    }
};
