<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Guardians — per-school tenant database.
 *
 * The tenant `guardians` table was created with a single `name` column and a
 * `relationship` column of its own. The Guardian model and every write path
 * (student registration in particular) use the central shape instead:
 * first_name + last_name, and no relationship column — that lives on the
 * guardian_student pivot's `relation` column. Registering a student with a
 * guardian therefore failed in every tenant database ("Unknown column
 * 'first_name'").
 *
 * Additive and data-preserving: `name` and `relationship` are kept (now
 * unused by the app) and split into the new columns for any guardian already
 * on file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guardians', function (Blueprint $table) {
            if (! Schema::hasColumn('guardians', 'first_name')) {
                $table->string('first_name')->nullable()->after('user_id');
            }
            if (! Schema::hasColumn('guardians', 'last_name')) {
                $table->string('last_name')->nullable()->after('first_name');
            }
            if (! Schema::hasColumn('guardians', 'address')) {
                $table->string('address')->nullable()->after('email');
            }
        });

        if (Schema::hasColumn('guardians', 'name')) {
            foreach (DB::table('guardians')->whereNull('first_name')->get(['id', 'name']) as $guardian) {
                $parts = preg_split('/\s+/', trim((string) $guardian->name), 2);
                DB::table('guardians')->where('id', $guardian->id)->update([
                    'first_name' => $parts[0] !== '' ? $parts[0] : 'Guardian',
                    'last_name' => $parts[1] ?? '',
                ]);
            }
        }

        // first_name is required going forward (guardians created before this
        // migration are backfilled above, so none are left null).
        Schema::table('guardians', function (Blueprint $table) {
            $table->string('first_name')->nullable(false)->default('')->change();
            $table->string('last_name')->nullable(false)->default('')->change();

            // The app no longer writes `name` (first_name + last_name replace it), but
            // it was NOT NULL with no default — every write that doesn't set it, i.e.
            // everything from now on, failed outright.
            if (Schema::hasColumn('guardians', 'name')) {
                $table->string('name')->nullable()->change();
            }
        });
    }

    public function down(): void
    {
        // Additive and data-preserving; nothing to undo safely.
    }
};
