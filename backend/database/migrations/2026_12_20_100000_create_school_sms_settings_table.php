<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Central table: one row per school that has been given its own SMS arrangement.
// A school with no row keeps using the platform's shared account, exactly as before.
// api_key / secret_key are stored encrypted (see SchoolSmsSetting casts).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_sms_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->unique()->constrained('schools')->cascadeOnDelete();
            $table->string('mode', 12)->default('platform'); // platform | custom | disabled
            $table->string('provider', 20)->nullable();       // kilakona | beem
            $table->string('sender_id', 20)->nullable();
            $table->text('api_key')->nullable();
            $table->text('secret_key')->nullable();
            $table->timestamp('verified_at')->nullable();     // last successful test send with these credentials
            $table->timestamp('last_tested_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_sms_settings');
    }
};
