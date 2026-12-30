<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'mysql';

    public function up(): void
    {
        Schema::connection('mysql')->table('school_registration_requests', function (Blueprint $table) {
            $table->string('payment_status', 20)->default('unpaid')->after('status'); // unpaid | paid
            $table->timestamp('payment_confirmed_at')->nullable()->after('payment_status');
            $table->foreignId('payment_confirmed_by')->nullable()->constrained('users')->nullOnDelete()->after('payment_confirmed_at');
            $table->string('payment_method', 60)->nullable()->after('payment_confirmed_by');  // e.g. M-Pesa, Cash, Bank
            $table->string('payment_reference', 100)->nullable()->after('payment_method');    // transaction ID
            $table->unsignedInteger('payment_amount_cents')->nullable()->after('payment_reference');
        });
    }

    public function down(): void
    {
        Schema::connection('mysql')->table('school_registration_requests', function (Blueprint $table) {
            $table->dropForeign(['payment_confirmed_by']);
            $table->dropColumn([
                'payment_status', 'payment_confirmed_at', 'payment_confirmed_by',
                'payment_method', 'payment_reference', 'payment_amount_cents',
            ]);
        });
    }
};
