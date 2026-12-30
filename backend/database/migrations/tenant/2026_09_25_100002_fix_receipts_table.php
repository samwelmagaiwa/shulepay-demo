<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('receipts')) {
            // Add student_id if missing
            if (! Schema::hasColumn('receipts', 'student_id')) {
                Schema::table('receipts', function (Blueprint $table) {
                    $table->unsignedBigInteger('student_id')->nullable()->after('id');
                });
            }

            // Add issued_at if missing
            if (! Schema::hasColumn('receipts', 'issued_at')) {
                Schema::table('receipts', function (Blueprint $table) {
                    $table->timestamp('issued_at')->nullable()->after('student_id');
                });
            }

            // Make old tenant-specific columns nullable to prevent INSERT NOT NULL failures
            DB::statement('ALTER TABLE `receipts` MODIFY COLUMN `invoice_id` BIGINT UNSIGNED NULL');
            DB::statement('ALTER TABLE `receipts` MODIFY COLUMN `amount_cents` BIGINT UNSIGNED NULL');
            DB::statement('ALTER TABLE `receipts` MODIFY COLUMN `payment_method` VARCHAR(255) NULL');
            DB::statement('ALTER TABLE `receipts` MODIFY COLUMN `received_at` TIMESTAMP NULL');
        }
    }

    public function down(): void
    {
        // Safe down
    }
};
