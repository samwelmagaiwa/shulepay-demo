<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Add attempted_at (central DB login_history has this; tenant schema was missing it)
        if (! Schema::hasColumn('login_history', 'attempted_at')) {
            Schema::table('login_history', function (Blueprint $table) {
                $table->timestamp('attempted_at')->nullable()->after('status');
            });
        }

        // Make user_id nullable — auth()->id() returns null for failed logins with
        // unknown email, and we should record those without violating NOT NULL.
        if (Schema::hasColumn('login_history', 'user_id')) {
            $db = DB::connection()->getDatabaseName();
            $fks = DB::select('
                SELECT CONSTRAINT_NAME
                FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?
                  AND REFERENCED_TABLE_NAME IS NOT NULL
                LIMIT 1
            ', [$db, 'login_history', 'user_id']);

            if (! empty($fks)) {
                Schema::table('login_history', fn ($t) => $t->dropForeign($fks[0]->CONSTRAINT_NAME));
            }

            Schema::table('login_history', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        Schema::table('login_history', function (Blueprint $table) {
            if (Schema::hasColumn('login_history', 'attempted_at')) {
                $table->dropColumn('attempted_at');
            }
        });
    }
};
