<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Some school databases were provisioned before expenses.spent_at was renamed to expense_date and
 * still carry BOTH columns, with the old spent_at required and without a default. The app only
 * writes expense_date, so saving any expense there failed ("Field 'spent_at' doesn't have a
 * default value") — including the expense a supplier bill books when the owner approves it.
 * The old column is kept (it may hold history) but no longer required.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('expenses') && Schema::hasColumn('expenses', 'spent_at')) {
            DB::statement('ALTER TABLE `expenses` MODIFY `spent_at` DATE NULL');
        }
    }

    public function down(): void
    {
        // Not reversible: restoring NOT NULL would fail on rows written without it.
    }
};
