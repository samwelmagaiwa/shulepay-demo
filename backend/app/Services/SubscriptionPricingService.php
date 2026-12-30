<?php

namespace App\Services;

use App\Models\School;
use App\Models\SubscriptionPricingTier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class SubscriptionPricingService
{
    public function __construct(private readonly TenancyManager $tenancy) {}

    /**
     * Calculate the subscription amount for a school.
     *
     * Returns an array with:
     *   - amount_cents        : total to charge
     *   - price_per_student   : rate used (cents)
     *   - student_count       : actual student count
     *   - months              : months being purchased
     *   - currency            : e.g. TZS
     *   - tier_label          : human label of the matched tier
     *   - breakdown           : human-readable calculation string
     *   - tier                : the matched SubscriptionPricingTier or null
     */
    public function calculate(School $school, string $plan, int $months): array
    {
        $studentCount = $this->fetchStudentCount($school);
        $tier = SubscriptionPricingTier::resolve($plan);

        if (! $tier) {
            return [
                'amount_cents' => null,
                'price_per_student' => null,
                'student_count' => $studentCount,
                'months' => $months,
                'currency' => 'TZS',
                'tier_label' => null,
                'breakdown' => null,
                'tier' => null,
            ];
        }

        $amountCents = $tier->price_per_student_cents * $studentCount * $months;
        $rateFormatted = number_format($tier->price_per_student_cents / 100, 0, '.', ',');
        $totalFormatted = number_format($amountCents / 100, 0, '.', ',');

        return [
            'amount_cents' => $amountCents,
            'price_per_student' => $tier->price_per_student_cents,
            'student_count' => $studentCount,
            'months' => $months,
            'currency' => $tier->currency,
            'tier_label' => $tier->label,
            'breakdown' => "{$studentCount} wanafunzi × {$tier->currency} {$rateFormatted}/mwanafunzi × miezi {$months} = {$tier->currency} {$totalFormatted}",
            'tier' => $tier,
        ];
    }

    /**
     * The price of a plan for a known number of students. Unlike calculate() it never touches
     * the tenant connection, so it is safe inside a school's own request.
     *
     * @return array{amount_cents: ?int, price_per_student: ?int, student_count: int, months: int, currency: string}
     */
    public function quote(string $plan, int $months, int $studentCount): array
    {
        $tier = SubscriptionPricingTier::resolve($plan);

        return [
            'amount_cents' => $tier ? $tier->price_per_student_cents * $studentCount * $months : null,
            'price_per_student' => $tier?->price_per_student_cents,
            'student_count' => $studentCount,
            'months' => $months,
            'currency' => $tier?->currency ?? 'TZS',
        ];
    }

    /** One flat price per plan — picks the single active tier per plan. */
    public function allTiers(): array
    {
        return SubscriptionPricingTier::active()
            ->orderBy('plan')
            ->orderBy('min_students')
            ->get()
            ->groupBy('plan')
            ->map(fn ($tiers) => $this->formatTier($tiers->first()))
            ->toArray();
    }

    public function formatTier(SubscriptionPricingTier $t): array
    {
        return [
            'id' => $t->id,
            'plan' => $t->plan,
            'price_per_student_cents' => $t->price_per_student_cents,
            'price_per_student' => $t->price_per_student_cents / 100,
            'currency' => $t->currency,
            'label' => ucfirst($t->plan),
            'is_active' => $t->is_active,
        ];
    }

    private function fetchStudentCount(School $school): int
    {
        if (! $school->is_provisioned || ! $school->database) {
            return 0;
        }

        try {
            $this->tenancy->initialize($school);

            return (int) DB::connection('tenant')->table('students')->count();
        } catch (\Throwable $e) {
            Log::warning("[PricingService] student count failed for school {$school->id}: {$e->getMessage()}");

            return 0;
        } finally {
            $this->tenancy->end();
        }
    }
}
