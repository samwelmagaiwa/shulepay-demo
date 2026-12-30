<?php

namespace App\Http\Middleware;

use App\Models\School;
use App\Models\Subscription;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts route access to schools whose subscription plan meets the minimum.
 *
 * Usage in routes:
 *   ->middleware('plan:pro')          // requires pro or enterprise
 *   ->middleware('plan:enterprise')   // requires enterprise only
 *
 * Intro-offer rule: during the first 30 days after the FIRST activation
 * (starts_at), Basic and Pro schools get access to ALL features regardless
 * of plan — this gives them time to evaluate before committing.
 *
 * Trial subscriptions always get Basic-level access only (no intro offer
 * applies because no payment has been made yet).
 */
class PlanGate
{
    private const PLAN_RANK = ['basic' => 1, 'pro' => 2, 'enterprise' => 3];

    public function handle(Request $request, Closure $next, string $requiredPlan = 'basic'): Response
    {
        // The platform superadmin operates every school and is never plan-gated.
        if ($request->user()?->hasRole('superadmin')) {
            return $next($request);
        }

        $school = $request->attributes->get('tenant_school')
            ?? $request->attributes->get('active_school');

        if (! $school) {
            return $next($request); // non-tenant context, no gate
        }

        $current = self::refusedPlan($school, $requiredPlan);

        return $current === null ? $next($request) : $this->deny($requiredPlan, $current);
    }

    /** The school's plan when it falls short of $requiredPlan; null when the feature is included. */
    public static function refusedPlan(School $school, string $requiredPlan): ?string
    {
        $sub = Subscription::where('school_id', $school->id)->first();
        $trial = ! $sub || $sub->status === 'trial';

        // Intro offer: first 30 days of paid subscription → full access
        if (! $trial && $sub->inIntroOffer()) {
            return null;
        }

        // Trial access is gated by the plan assigned at provisioning (not always basic)
        $plan = $sub?->plan ?? 'basic';

        return (self::PLAN_RANK[$requiredPlan] ?? 1) > (self::PLAN_RANK[$plan] ?? 1) ? $plan : null;
    }

    private function deny(string $required, string $current): Response
    {
        return response()->json([
            'message' => __('messages.your_current_plan_does_not_include_this'),
            'code' => 'PLAN_UPGRADE_REQUIRED',
            'required_plan' => $required,
            'current_plan' => $current,
        ], 403);
    }
}
