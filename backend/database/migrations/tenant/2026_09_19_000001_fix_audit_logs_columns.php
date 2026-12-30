<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $hasBefore = Schema::hasColumn('audit_logs', 'before');
        $hasAfter = Schema::hasColumn('audit_logs', 'after');
        $hasOldValues = Schema::hasColumn('audit_logs', 'old_values');
        $hasNewValues = Schema::hasColumn('audit_logs', 'new_values');

        if (! $hasBefore && $hasOldValues) {
            Schema::table('audit_logs', fn ($t) => $t->renameColumn('old_values', 'before'));
        } elseif (! $hasBefore) {
            Schema::table('audit_logs', fn ($t) => $t->json('before')->nullable()->after('model_id'));
        }

        if (! $hasAfter && $hasNewValues) {
            Schema::table('audit_logs', fn ($t) => $t->renameColumn('new_values', 'after'));
        } elseif (! $hasAfter) {
            Schema::table('audit_logs', fn ($t) => $t->json('after')->nullable()->after('before'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('audit_logs', 'before')) {
            Schema::table('audit_logs', fn ($t) => $t->renameColumn('before', 'old_values'));
        }
        if (Schema::hasColumn('audit_logs', 'after')) {
            Schema::table('audit_logs', fn ($t) => $t->renameColumn('after', 'new_values'));
        }
    }
};
