<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'mysql';

    public function up(): void
    {
        Schema::connection('mysql')->create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();

            $table->string('plan', 20);
            $table->integer('months');
            $table->unsignedBigInteger('amount_cents')->default(0);
            $table->string('currency', 3)->default('TZS');
            $table->string('payment_reference', 120)->nullable();

            $table->timestamp('period_starts_at')->nullable();
            $table->timestamp('period_ends_at')->nullable();

            // What status the subscription moved TO after this payment
            $table->string('resulting_status', 20)->default('active');

            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index('school_id');
            $table->index(['school_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::connection('mysql')->dropIfExists('subscription_payments');
    }
};
