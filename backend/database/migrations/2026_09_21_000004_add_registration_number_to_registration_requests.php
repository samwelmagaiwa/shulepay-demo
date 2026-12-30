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
            $table->string('registration_number', 50)->nullable()->after('address');
        });
    }

    public function down(): void
    {
        Schema::connection('mysql')->table('school_registration_requests', function (Blueprint $table) {
            $table->dropColumn('registration_number');
        });
    }
};
