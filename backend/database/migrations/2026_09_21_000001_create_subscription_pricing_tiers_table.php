<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'mysql';

    public function up(): void
    {
        Schema::connection('mysql')->create('subscription_pricing_tiers', function (Blueprint $table) {
            $table->id();
            $table->string('plan', 20);                          // basic | pro | enterprise
            $table->unsignedInteger('min_students');             // inclusive lower bound
            $table->unsignedInteger('max_students')->nullable(); // inclusive upper bound; null = unlimited
            $table->unsignedBigInteger('price_per_student_cents'); // e.g. 20000 = TZS 200.00
            $table->string('currency', 3)->default('TZS');
            $table->string('label', 80)->nullable();             // human-readable e.g. "Basic 1–499"
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['plan', 'is_active']);
            $table->index(['plan', 'min_students', 'max_students']);
        });

        // Seed default tiers.
        // Plan = price level (Basic cheapest, Enterprise premium).
        // Every plan covers all student ranges so any school can be assigned any plan.
        // Student ranges give volume discounts within each plan.
        $now = now();
        $tiers = [
            // ── Basic ─────────────────────────────────────────────────────
            ['plan' => 'basic', 'min_students' => 1,    'max_students' => 499,  'price_per_student_cents' => 20000, 'label' => 'Basic (1–499)',    'currency' => 'TZS'],
            ['plan' => 'basic', 'min_students' => 500,  'max_students' => 999,  'price_per_student_cents' => 18000, 'label' => 'Basic (500–999)',  'currency' => 'TZS'],
            ['plan' => 'basic', 'min_students' => 1000, 'max_students' => null, 'price_per_student_cents' => 15000, 'label' => 'Basic (1000+)',   'currency' => 'TZS'],

            // ── Pro ───────────────────────────────────────────────────────
            ['plan' => 'pro', 'min_students' => 1,    'max_students' => 499,  'price_per_student_cents' => 30000, 'label' => 'Pro (1–499)',    'currency' => 'TZS'],
            ['plan' => 'pro', 'min_students' => 500,  'max_students' => 999,  'price_per_student_cents' => 27000, 'label' => 'Pro (500–999)', 'currency' => 'TZS'],
            ['plan' => 'pro', 'min_students' => 1000, 'max_students' => null, 'price_per_student_cents' => 23000, 'label' => 'Pro (1000+)',   'currency' => 'TZS'],

            // ── Enterprise ────────────────────────────────────────────────
            ['plan' => 'enterprise', 'min_students' => 1,    'max_students' => 499,  'price_per_student_cents' => 45000, 'label' => 'Enterprise (1–499)',   'currency' => 'TZS'],
            ['plan' => 'enterprise', 'min_students' => 500,  'max_students' => 999,  'price_per_student_cents' => 40000, 'label' => 'Enterprise (500–999)', 'currency' => 'TZS'],
            ['plan' => 'enterprise', 'min_students' => 1000, 'max_students' => null, 'price_per_student_cents' => 35000, 'label' => 'Enterprise (1000+)',   'currency' => 'TZS'],
        ];

        foreach ($tiers as &$tier) {
            $tier['is_active'] = true;
            $tier['created_at'] = $now;
            $tier['updated_at'] = $now;
        }

        DB::connection('mysql')
            ->table('subscription_pricing_tiers')
            ->insert($tiers);
    }

    public function down(): void
    {
        Schema::connection('mysql')->dropIfExists('subscription_pricing_tiers');
    }
};
