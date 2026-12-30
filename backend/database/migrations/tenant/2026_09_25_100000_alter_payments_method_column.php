<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Alter payments table method column to VARCHAR(50) to allow all PaymentMethod enum values safely
        if (Schema::hasTable('payments')) {
            DB::statement("ALTER TABLE `payments` MODIFY COLUMN `method` VARCHAR(50) NOT NULL DEFAULT 'cash'");
        }

        if (Schema::hasTable('supplier_payments')) {
            DB::statement("ALTER TABLE `supplier_payments` MODIFY COLUMN `method` VARCHAR(50) NOT NULL DEFAULT 'cash'");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payments')) {
            DB::statement("ALTER TABLE `payments` MODIFY COLUMN `method` ENUM('cash', 'mpesa', 'bank') NOT NULL DEFAULT 'cash'");
        }
    }
};
