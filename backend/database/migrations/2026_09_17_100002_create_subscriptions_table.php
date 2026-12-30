<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->enum('plan', ['trial', 'basic', 'pro', 'enterprise'])->default('trial');
            $table->enum('status', ['trial', 'active', 'grace', 'suspended', 'cancelled'])->default('trial');
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            // Grace period: school can still access briefly after expiry
            $table->timestamp('grace_ends_at')->nullable();
            $table->string('currency', 3)->default('TZS');
            $table->unsignedBigInteger('amount_cents')->default(0);
            $table->string('payment_reference')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};
