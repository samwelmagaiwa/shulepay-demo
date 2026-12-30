<?php

namespace App\Http\Controllers;

use App\Models\School;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Returns the current tenant's subscription status.
 *
 * Exempt from the subscription block in InitializeTenancy so the frontend
 * can always read status — even when the subscription is expired — to decide
 * which wall or banner to render.
 */
final class SubscriptionStatusController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $school = $request->attributes->get('tenant_school');

        // Fallback for the race condition where the subscription store fires on
        // boot before auth.fetchMe() completes and the X-School-Id header isn't
        // set yet — resolve from the authenticated user's own school association.
        if (! $school && ($userId = auth('sanctum')->user()?->school_id)) {
            $school = School::find($userId);
        }

        if (! $school) {
            return response()->json(['message' => __('messages.not_a_tenant_request')], 400);
        }

        $sub = Subscription::where('school_id', $school->id)->first();

        if (! $sub) {
            return response()->json([
                'status' => 'none',
                'is_active' => false,
                'code' => 'NO_SUBSCRIPTION',
            ]);
        }

        return response()->json([
            'status' => $sub->status,
            'plan' => $sub->plan,
            'is_active' => $sub->isActive(),
            'in_intro_offer' => $sub->inIntroOffer(),
            'days_left' => $sub->daysLeft(),
            'is_expiring_soon' => $sub->isExpiringSoon(7),
            'trial_ends_at' => $sub->trial_ends_at?->toDateString(),
            'expires_at' => $sub->expires_at?->toDateString(),
            'grace_ends_at' => $sub->grace_ends_at?->toDateString(),
        ]);
    }

    public function billing(Request $request): JsonResponse
    {
        $school = $request->attributes->get('tenant_school');

        if (! $school) {
            return response()->json(['message' => __('messages.not_a_tenant_request')], 400);
        }

        $sub = Subscription::where('school_id', $school->id)->first();

        $payments = SubscriptionPayment::where('school_id', $school->id)
            ->with('activatedBy:id,name')
            ->orderByDesc('period_starts_at')
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'plan' => $p->plan,
                'months' => $p->months,
                'amount_cents' => $p->amount_cents,
                'currency' => $p->currency ?? 'TZS',
                'payment_reference' => $p->payment_reference,
                'period_starts_at' => $p->period_starts_at?->toDateString(),
                'period_ends_at' => $p->period_ends_at?->toDateString(),
                'resulting_status' => $p->resulting_status,
                'activated_by' => $p->activatedBy?->name,
                'created_at' => $p->created_at->toDateString(),
            ]);

        return response()->json([
            'school' => [
                'name' => $school->name,
                'code' => $school->code,
                'level' => $school->level,
                'region' => $school->region,
                'created_at' => $school->created_at?->toDateString(),
            ],
            'subscription' => $sub ? [
                'status' => $sub->status,
                'plan' => $sub->plan,
                'is_active' => $sub->isActive(),
                'days_left' => $sub->daysLeft(),
                'is_expiring_soon' => $sub->isExpiringSoon(14),
                'trial_ends_at' => $sub->trial_ends_at?->toDateString(),
                'starts_at' => $sub->starts_at?->toDateString(),
                'expires_at' => $sub->expires_at?->toDateString(),
                'grace_ends_at' => $sub->grace_ends_at?->toDateString(),
            ] : null,
            'payments' => $payments,
        ]);
    }
}
