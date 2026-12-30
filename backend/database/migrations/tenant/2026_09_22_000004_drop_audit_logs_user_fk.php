<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // auth()->id() in tenant mode returns the central-DB user ID (Sanctum validates
        // tokens before InitializeTenancy switches the connection). The FK to tenant users
        // therefore always fails for cross-DB user IDs. Drop the constraint; the column
        // remains for reference.
        $table = 'audit_logs';
        $fkName = $this->findForeignKey($table, 'user_id');

        if ($fkName) {
            Schema::table($table, fn ($t) => $t->dropForeign($fkName));
        }
    }

    public function down(): void
    {
        Schema::table('audit_logs', function ($table) {
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    private function findForeignKey(string $table, string $column): ?string
    {
        $db = DB::connection()->getDatabaseName();
        $row = DB::select('
            SELECT CONSTRAINT_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?
              AND REFERENCED_TABLE_NAME IS NOT NULL
            LIMIT 1
        ', [$db, $table, $column]);

        return $row[0]->CONSTRAINT_NAME ?? null;
    }
};
