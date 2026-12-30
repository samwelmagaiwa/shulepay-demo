<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            // Name of the tenant database provisioned for this school.
            // NULL until the school has been provisioned.
            $table->string('database', 100)->nullable()->unique()->after('slug');
            $table->boolean('is_provisioned')->default(false)->after('database');
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->dropColumn(['database', 'is_provisioned']);
        });
    }
};
