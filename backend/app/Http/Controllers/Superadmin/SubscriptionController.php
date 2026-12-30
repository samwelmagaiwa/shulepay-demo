<?php

namespace App\Http\Controllers\Superadmin;

use App\Actions\ActivateSubscription;
use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\ServiceAgreement;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Services\AuditLogger;
use App\Services\TenancyManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SubscriptionController extends Controller
{
    /**
     * GET /superadmin/schools/{school}/history
     * Full client profile: school info, current subscription, and billing history.
     */
    public function history(School $school): JsonResponse
    {
        $sub = $school->subscription;

        $payments = SubscriptionPayment::where('school_id', $school->id)
            ->with('activatedBy:id,name')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (SubscriptionPayment $p) => [
                'id' => $p->id,
                'plan' => $p->plan,
                'months' => $p->months,
                'amount_cents' => $p->amount_cents,
                'currency' => $p->currency,
                'payment_reference' => $p->payment_reference,
                'period_starts_at' => $p->period_starts_at?->toDateString(),
                'period_ends_at' => $p->period_ends_at?->toDateString(),
                'resulting_status' => $p->resulting_status,
                'activated_by' => $p->activatedBy?->name,
                'created_at' => $p->created_at->toDateTimeString(),
            ]);

        return response()->json([
            'data' => [
                'school' => [
                    'id' => $school->id,
                    'name' => $school->name,
                    'slug' => $school->slug,
                    'level' => $school->level,
                    'code' => $school->code,
                    'registration_number' => $school->registration_number,
                    'region' => $school->region,
                    'district' => $school->district,
                    'phone' => $school->phone,
                    'email' => $school->email,
                    'is_provisioned' => $school->is_provisioned,
                    'is_active' => $school->is_active,
                    'provisioned_at' => $school->created_at->toDateTimeString(),
                ],
                'subscription' => $sub ? [
                    'id' => $sub->id,
                    'plan' => $sub->plan,
                    'status' => $sub->status,
                    'is_active' => $sub->isActive(),
                    'days_left' => $sub->daysLeft(),
                    'trial_ends_at' => $sub->trial_ends_at?->toDateTimeString(),
                    'starts_at' => $sub->starts_at?->toDateTimeString(),
                    'expires_at' => $sub->expires_at?->toDateTimeString(),
                    'grace_ends_at' => $sub->grace_ends_at?->toDateTimeString(),
                    'currency' => $sub->currency,
                    'amount_cents' => $sub->amount_cents,
                ] : null,
                'payments' => $payments,
            ],
        ]);
    }

    /**
     * GET /superadmin/subscriptions
     * All schools with their current subscription record.
     */
    public function index(Request $request): JsonResponse
    {
        $query = School::with(['subscription'])
            ->orderBy('name');

        if ($search = $request->query('search')) {
            $query->where('name', 'like', "%{$search}%");
        }

        if ($status = $request->query('status')) {
            $query->whereHas('subscription', fn ($q) => $q->where('status', $status));
        }

        $latest = ServiceAgreement::orderBy('id')->get(['school_id', 'status'])->groupBy('school_id')->map(fn ($g) => $g->last()->status);
        $schools = $query->get()->map(fn (School $s) => $this->format($s) + ['agreement_status' => $latest[$s->id] ?? null]);

        return response()->json(['data' => $schools]);
    }

    /**
     * POST /superadmin/schools/{school}/subscription/activate
     * Manually activate or renew a subscription after payment confirmed.
     */
    public function activate(Request $request, School $school, ActivateSubscription $action): JsonResponse
    {
        $data = $request->validate([
            'months' => 'required|integer|min:1|max:24',
            'amount_cents' => 'required|integer|min:0',
            'reference' => 'required|string|max:120',
            'plan' => 'sometimes|in:basic,pro,enterprise',
            'currency' => 'sometimes|string|size:3',
            'skip_agreement' => 'sometimes|boolean',
        ]);

        // The service is activated only after the school's agreement has been accepted. A school
        // that predates agreements can still be activated, but the override is deliberate and audited.
        $skipAgreement = $request->boolean('skip_agreement');
        $hadAgreement = ServiceAgreement::coversActivation($school);
        if (config('agreements.required_for_activation') && ! $skipAgreement && ! $hadAgreement) {
            return response()->json(['message' => __('messages.agreement_required_before_activation'), 'code' => 'AGREEMENT_REQUIRED'], 422);
        }

        $subscription = $action->execute(
            school       : $school,
            months       : $data['months'],
            amountCents  : $data['amount_cents'],
            reference    : $data['reference'],
            plan         : $data['plan'] ?? 'basic',
            currency     : $data['currency'] ?? 'TZS',
            activatedBy  : auth()->id(),
        );

        ServiceAgreement::where('school_id', $school->id)->where('status', ServiceAgreement::ACCEPTED)
            ->update(['status' => ServiceAgreement::ACTIVE, 'activated_at' => now()]);

        AuditLogger::log('subscription.activated', $school, [
            'without_agreement' => ! $hadAgreement,
            'months' => $data['months'],
            'expires_at' => $subscription->expires_at,
            'reference' => $data['reference'],
            'amount_cents' => $data['amount_cents'],
            'activated_by' => auth()->id(),
        ]);

        return response()->json([
            'message' => "Subscription activated. Expires {$subscription->expires_at->toDateString()}.",
            'data' => $this->format($school->fresh(['subscription'])),
        ]);
    }

    /**
     * POST /superadmin/schools/{school}/subscription/suspend
     */
    public function suspend(School $school): JsonResponse
    {
        $sub = Subscription::where('school_id', $school->id)->first();

        if (! $sub) {
            return response()->json(['message' => __('messages.no_subscription_found')], 404);
        }

        $sub->update(['status' => 'suspended']);

        AuditLogger::log('subscription.suspended', $school, ['suspended_by' => auth()->id()]);

        return response()->json([
            'message' => __('messages.subscription_suspended'),
            'data' => $this->format($school->fresh(['subscription'])),
        ]);
    }

    /**
     * POST /superadmin/schools/{school}/subscription/unsuspend
     */
    public function unsuspend(School $school): JsonResponse
    {
        $sub = Subscription::where('school_id', $school->id)->first();

        if (! $sub) {
            return response()->json(['message' => __('messages.no_subscription_found')], 404);
        }

        // Restore to whatever state the dates say it should be in
        $now = now();
        $status = match (true) {
            $sub->grace_ends_at && $sub->grace_ends_at->isFuture() => 'grace',
            $sub->expires_at && $sub->expires_at->isFuture() => 'active',
            $sub->trial_ends_at && $sub->trial_ends_at->isFuture() => 'trial',
            default => 'active',
        };

        $sub->update(['status' => $status]);

        AuditLogger::log('subscription.unsuspended', $school, ['restored_to' => $status, 'by' => auth()->id()]);

        return response()->json([
            'message' => "Subscription restored to '{$status}'.",
            'data' => $this->format($school->fresh(['subscription'])),
        ]);
    }

    /**
     * POST /superadmin/schools/{school}/subscription/cancel
     */
    public function cancel(School $school): JsonResponse
    {
        $sub = Subscription::where('school_id', $school->id)->first();

        if (! $sub) {
            return response()->json(['message' => __('messages.no_subscription_found')], 404);
        }

        $sub->update(['status' => 'cancelled', 'grace_ends_at' => null]);

        AuditLogger::log('subscription.cancelled', $school, ['cancelled_by' => auth()->id()]);

        return response()->json([
            'message' => __('messages.subscription_cancelled'),
            'data' => $this->format($school->fresh(['subscription'])),
        ]);
    }

    /**
     * GET /superadmin/schools/{school}/subscription/payments
     * Full billing history for a school.
     */
    public function payments(School $school): JsonResponse
    {
        $payments = SubscriptionPayment::where('school_id', $school->id)
            ->with('activatedBy:id,name')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (SubscriptionPayment $p) => [
                'id' => $p->id,
                'plan' => $p->plan,
                'months' => $p->months,
                'amount_cents' => $p->amount_cents,
                'currency' => $p->currency,
                'payment_reference' => $p->payment_reference,
                'period_starts_at' => $p->period_starts_at?->toDateString(),
                'period_ends_at' => $p->period_ends_at?->toDateString(),
                'resulting_status' => $p->resulting_status,
                'activated_by' => $p->activatedBy?->name,
                'created_at' => $p->created_at->toDateTimeString(),
            ]);

        return response()->json(['data' => $payments]);
    }

    /**
     * GET /superadmin/schools/{school}/student-count
     */
    public function studentCount(School $school, TenancyManager $tenancy): JsonResponse
    {
        if (! $school->is_provisioned || ! $school->database) {
            return response()->json(['count' => 0]);
        }

        try {
            $tenancy->initialize($school);
            $count = DB::connection('tenant')->table('students')->count();
        } catch (\Throwable) {
            $count = 0;
        } finally {
            $tenancy->end();
        }

        return response()->json(['count' => $count]);
    }

    // ── Shared formatter ──────────────────────────────────────────────────────

    private function format(School $school): array
    {
        $sub = $school->subscription;

        return [
            'id' => $school->id,
            'name' => $school->name,
            'slug' => $school->slug,
            'is_provisioned' => $school->is_provisioned,
            'subscription' => $sub ? [
                'id' => $sub->id,
                'plan' => $sub->plan,
                'status' => $sub->status,
                'is_active' => $sub->isActive(),
                'days_left' => $sub->daysLeft(),
                'trial_ends_at' => $sub->trial_ends_at?->toDateTimeString(),
                'starts_at' => $sub->starts_at?->toDateTimeString(),
                'expires_at' => $sub->expires_at?->toDateTimeString(),
                'grace_ends_at' => $sub->grace_ends_at?->toDateTimeString(),
                'currency' => $sub->currency,
                'amount_cents' => $sub->amount_cents,
                'payment_reference' => $sub->payment_reference,
            ] : null,
        ];
    }
}
