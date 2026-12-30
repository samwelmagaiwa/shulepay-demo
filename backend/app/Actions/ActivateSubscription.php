<?php

namespace App\Actions;

use App\Models\School;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

final class ActivateSubscription
{
    /**
     * Activate or renew a school's subscription.
     *
     * Extension logic:
     *  - Still-active paid plan → extend from current expires_at.
     *  - Everything else (trial, expired, grace, suspended) → start fresh from now.
     *
     * Every activation is recorded in subscription_payments so billing history
     * is never lost when the main row is updated.
     */
    public function execute(
        School $school,
        int $months,
        int $amountCents,
        string $reference,
        string $plan = 'basic',
        string $currency = 'TZS',
        ?int $activatedBy = null,
    ): Subscription {
        return DB::connection('mysql')->transaction(function () use (
            $school, $months, $amountCents, $reference, $plan, $currency, $activatedBy
        ) {
            $sub = Subscription::where('school_id', $school->id)->lockForUpdate()->first();
            $now = Carbon::now();

            // Determine period start/end
            $startsAt = $now;
            $expiresAt = ($sub && $sub->status === 'active' && $sub->expires_at?->isFuture())
                ? $sub->expires_at->copy()->addMonths($months)
                : $now->copy()->addMonths($months);

            if ($sub) {
                $sub->update([
                    'plan' => $plan,
                    'status' => 'active',
                    'starts_at' => $startsAt,
                    'expires_at' => $expiresAt,
                    'grace_ends_at' => null,
                    'currency' => $currency,
                    'amount_cents' => $amountCents,
                    'payment_reference' => $reference,
                ]);
            } else {
                $sub = Subscription::create([
                    'school_id' => $school->id,
                    'plan' => $plan,
                    'status' => 'active',
                    'starts_at' => $startsAt,
                    'expires_at' => $expiresAt,
                    'currency' => $currency,
                    'amount_cents' => $amountCents,
                    'payment_reference' => $reference,
                ]);
            }

            // Persist payment record — this is the immutable history entry
            SubscriptionPayment::create([
                'school_id' => $school->id,
                'activated_by' => $activatedBy,
                'plan' => $plan,
                'months' => $months,
                'amount_cents' => $amountCents,
                'currency' => $currency,
                'payment_reference' => $reference,
                'period_starts_at' => $startsAt,
                'period_ends_at' => $expiresAt,
                'resulting_status' => 'active',
            ]);

            return $sub->fresh();
        });
    }
}
