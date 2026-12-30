<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// SMS is now off by default for a school with no settings row. Schools that exist today were
// already sending from the shared ShulePay account, so give each of them an explicit
// "platform" row and nothing changes for them. Only schools created from now on start off.
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        $rows = DB::table('schools')
            ->whereNotIn('id', DB::table('school_sms_settings')->select('school_id'))
            ->pluck('id')
            ->map(fn ($id) => ['school_id' => $id, 'mode' => 'platform', 'created_at' => $now, 'updated_at' => $now])
            ->all();

        if ($rows) {
            DB::table('school_sms_settings')->insert($rows);
        }
    }

    public function down(): void
    {
        // Rows are harmless to keep; the previous behaviour is "no row = shared account".
    }
};
