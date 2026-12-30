<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fills in the missing Pro and Enterprise sub-range tiers.
 *
 * The original migration only seeded one tier per plan (Basic 1–499,
 * Pro 500–999, Enterprise 1000+). This left Pro and Enterprise with
 * no match for schools with fewer students than their range floor,
 * making the calculate endpoint return no tier. Every plan now covers
 * all student ranges so any school can use any plan.
 */
return new class extends Migration
{
    protected $connection = 'mysql';

    public function up(): void
    {
        $now = now();

        $missing = [
            // ── Basic — add 500-999 and 1000+ ranges ─────────────────────
            ['plan' => 'basic', 'min_students' => 500,  'max_students' => 999,  'price_per_student_cents' => 18000, 'label' => 'Basic (500–999)',  'currency' => 'TZS'],
            ['plan' => 'basic', 'min_students' => 1000, 'max_students' => null, 'price_per_student_cents' => 15000, 'label' => 'Basic (1000+)',   'currency' => 'TZS'],

            // ── Pro — add 1–499 and 1000+ ranges ─────────────────────────
            ['plan' => 'pro',   'min_students' => 1,    'max_students' => 499,  'price_per_student_cents' => 30000, 'label' => 'Pro (1–499)',    'currency' => 'TZS'],
            ['plan' => 'pro',   'min_students' => 1000, 'max_students' => null, 'price_per_student_cents' => 23000, 'label' => 'Pro (1000+)',   'currency' => 'TZS'],

            // ── Enterprise — add 1–499 and 500–999 ranges ────────────────
            ['plan' => 'enterprise', 'min_students' => 1,   'max_students' => 499,  'price_per_student_cents' => 45000, 'label' => 'Enterprise (1–499)',   'currency' => 'TZS'],
            ['plan' => 'enterprise', 'min_students' => 500, 'max_students' => 999,  'price_per_student_cents' => 40000, 'label' => 'Enterprise (500–999)', 'currency' => 'TZS'],
        ];

        foreach ($missing as &$tier) {
            // Skip if this exact plan+min_students combo already exists
            $exists = DB::connection('mysql')
                ->table('subscription_pricing_tiers')
                ->where('plan', $tier['plan'])
                ->where('min_students', $tier['min_students'])
                ->exists();

            if (! $exists) {
                DB::connection('mysql')->table('subscription_pricing_tiers')->insert(
                    array_merge($tier, ['is_active' => true, 'created_at' => $now, 'updated_at' => $now])
                );
            }
        }
    }

    public function down(): void
    {
        DB::connection('mysql')
            ->table('subscription_pricing_tiers')
            ->whereIn('plan', ['basic', 'pro', 'enterprise'])
            ->where(function ($q) {
                $q->where(fn ($i) => $i->where('plan', 'basic')->whereIn('min_students', [500, 1000]))
                    ->orWhere(fn ($i) => $i->where('plan', 'pro')->whereIn('min_students', [1, 1000]))
                    ->orWhere(fn ($i) => $i->where('plan', 'enterprise')->whereIn('min_students', [1, 500]));
            })
            ->delete();
    }
};
