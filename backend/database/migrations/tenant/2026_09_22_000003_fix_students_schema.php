<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Split legacy `name` column into first_name / last_name
        if (Schema::hasColumn('students', 'name') && ! Schema::hasColumn('students', 'first_name')) {
            Schema::table('students', function (Blueprint $table) {
                $table->string('first_name')->after('id')->default('');
                $table->string('middle_name')->nullable()->after('first_name');
                $table->string('last_name')->after('middle_name')->default('');
            });

            // Split existing name values: first word → first_name, rest → last_name
            DB::statement("
                UPDATE students
                SET
                    first_name = TRIM(SUBSTRING_INDEX(name, ' ', 1)),
                    last_name  = TRIM(SUBSTRING(name, LENGTH(SUBSTRING_INDEX(name, ' ', 1)) + 2))
            ");

            Schema::table('students', function (Blueprint $table) {
                $table->dropColumn('name');
            });
        }

        // Add missing model columns if absent
        Schema::table('students', function (Blueprint $table) {
            if (! Schema::hasColumn('students', 'middle_name')) {
                $table->string('middle_name')->nullable()->after('first_name');
            }
            if (! Schema::hasColumn('students', 'notes')) {
                $table->text('notes')->nullable();
            }
        });

        // Remove legacy admission_number from students (it belongs on enrollments)
        // Keep it for now — dropping could break existing data references
    }

    public function down(): void
    {
        if (Schema::hasColumn('students', 'first_name') && ! Schema::hasColumn('students', 'name')) {
            Schema::table('students', function (Blueprint $table) {
                $table->string('name')->after('id')->default('');
            });

            DB::statement("UPDATE students SET name = CONCAT(first_name, ' ', last_name)");

            Schema::table('students', function (Blueprint $table) {
                $table->dropColumn(['first_name', 'middle_name', 'last_name']);
            });
        }
    }
};
