<?php

// terms.number is used everywhere a term needs ordering or a compact label (the
// invoices TERM column badges, arrears carry-over, the term filter dropdown) but
// every tenant school provisioned before the column got a NOT NULL default had
// every row land with number = NULL — this tenant's own schema history added the
// column nullable with no default, so nothing ever backfilled it. Recover the
// number from the term's own name (every tenant term is named "FIRST/SECOND/
// THIRD/FOURTH TERM") and make the column NOT NULL going forward so this can't
// silently reoccur.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('terms', 'number')) {
            return;
        }

        $ordinals = [
            'FIRST' => 1,
            'SECOND' => 2,
            'THIRD' => 3,
            'FOURTH' => 4,
            'FIFTH' => 5,
            'SIXTH' => 6,
        ];

        foreach ($ordinals as $word => $number) {
            DB::table('terms')
                ->whereNull('number')
                ->where('name', 'like', "{$word}%")
                ->update(['number' => $number]);
        }

        // Whatever is left (a name that didn't match a known ordinal) falls back to
        // 1 rather than staying NULL and disappearing from every number-based view.
        DB::table('terms')->whereNull('number')->update(['number' => 1]);

        Schema::table('terms', function (Blueprint $table) {
            $table->unsignedTinyInteger('number')->default(1)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        // Data-recovery migration — no reason to ever reverse it.
    }
};
