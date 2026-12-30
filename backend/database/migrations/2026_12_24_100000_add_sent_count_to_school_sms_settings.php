<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Messages actually handed to the provider for each school, so the superadmin sees
// "sent / total" next to the provider's remaining balance.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('school_sms_settings', function (Blueprint $table) {
            $table->unsignedBigInteger('sent_count')->default(0)->after('last_error');
        });
    }

    public function down(): void
    {
        Schema::table('school_sms_settings', function (Blueprint $table) {
            $table->dropColumn('sent_count');
        });
    }
};
