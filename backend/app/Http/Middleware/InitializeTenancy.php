<?php

namespace App\Http\Middleware;

use App\Models\School;
use App\Models\Subscription;
use App\Models\User;
use App\Services\TenancyManager;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InitializeTenancy
{
    public function __construct(private TenancyManager $tenancy) {}

    // Routes that bypass tenancy entirely — only UNAUTHENTICATED public routes and
    // superadmin (central-DB-only operations). Authenticated routes (me, logout,
    // settings) must NOT be in this list: staff tokens live in the tenant DB, so
    // those routes need InitializeTenancy to switch to tenant before auth:sanctum runs.
    private const AUTH_PASSTHROUGH = [
        'api/auth/login',
        'api/auth/schools',
        'api/auth/forgot-password',
        'api/auth/verify-otp',
        'api/auth/reset-password',
        'api/2fa/*',
        'api/superadmin/*',
        // Public company contact for the blocked-account page: central data, needed before any school is usable.
        'api/platform/contact',
        // NOTE: school routes are intentionally NOT listed here.
        // School::$connection = 'mysql' so SchoolController always queries the central DB
        // regardless of tenant context. Bypassing tenancy would break staff auth because
        // their tokens live in the tenant DB and auth:sanctum needs the tenant connection.
    ];

    // Routes that go through full tenancy init (so tenant_school is resolved)
    // but are exempt from the subscription block — needed so expired/trial schools
    // can still read their own subscription status to render the correct wall/banner.
    private const SUBSCRIPTION_EXEMPT = [
        'api/subscription/status',
        'api/subscription/billing',
        'api/agreement/*',
    ];

    public function handle(Request $request, Closure $next): mixed
    {
        // Auth endpoints must work from any context — no tenancy required
        if ($request->is(self::AUTH_PASSTHROUGH)) {
            return $next($request);
        }

        $school = $this->resolveSchool($request);

        // No school context (base domain, no header) → superadmin/central access
        if ($school === null) {
            return $next($request);
        }

        if ($school === false) {
            // Superadmin with a stale/invalid school header → fall through to central DB
            // rather than hard-blocking them with a 404.
            $user = auth('sanctum')->user();
            if ($user && $user->hasRole('superadmin')) {
                return $next($request);
            }

            return response()->json([
                'message' => __('messages.school_not_found_or_not_yet_provisioned'),
            ], 404);
        }

        // The school is named by the client. auth() still reads the central database here, so
        // a user at this point is a central account: it must be assigned or granted the school.
        // Tenant tokens do not resolve yet and are bound to their own database anyway; a user
        // that was loaded from a school database is therefore not judged by central records.
        $central = auth('sanctum')->user();
        if ($central && $central->getConnectionName() !== 'tenant' && ! $this->mayEnter($central, $school)) {
            return response()->json(['message' => __('messages.you_do_not_have_access_to_this_3')], 403);
        }

        // Make the resolved school available to controllers (e.g. SubscriptionStatusController)
        $request->attributes->set('tenant_school', $school);

        // Subscription guard — skipped for routes that always need to return status
        // (so an expired school can still read its own subscription data).
        if (! $request->is(self::SUBSCRIPTION_EXEMPT)) {
            $access = $this->checkSubscription($school);
            if ($access !== null) {
                return $access;
            }
        }

        $this->tenancy->initialize($school);

        // In tenant mode the DB is already scoped to this school.
        // Remove school_id query param so controllers don't add manual
        // ->where('school_id', ...) clauses on tables that lack the column.
        $request->query->remove('school_id');
        $request->request->remove('school_id');

        return $next($request);
    }

    private function mayEnter(User $user, School $school): bool
    {
        if ($user->hasRole('superadmin')) {
            return true;
        }

        // A parent's records are keyed by user id, and inside a school a central id belongs
        // to somebody else: parents only ever enter with the school's own account.
        if ($user->getRoleNames()->diff(['parent', 'guardian'])->isEmpty()) {
            return false;
        }

        return $user->canAccessSchool((int) $school->id);
    }

    /**
     * Resolve the tenant school from the request.
     *
     * Priority: X-School-Id header → X-School-Slug header → subdomain slug.
     *
     * Returns null  → no school context (central/superadmin access).
     * Returns false → school identifier present but school not found/provisioned.
     * Returns School → resolved and ready to use.
     */
    private function resolveSchool(Request $request): School|null|false
    {
        // 1. Header-based resolution (used by the SPA school switcher — no page reload needed)
        $headerId = (int) $request->header('X-School-Id');
        $headerSlug = $request->header('X-School-Slug');

        if ($headerId > 0 || $headerSlug) {
            $user = auth('sanctum')->user();
            $isSuperadmin = $user && $user->hasRole('superadmin');

            // Superadmin can switch into any provisioned school, active or not.
            $query = $isSuperadmin
                ? School::where('is_provisioned', true)
                : School::where('is_active', true)->where('is_provisioned', true);

            $school = $headerId > 0
                ? $query->find($headerId)
                : $query->where('slug', $headerSlug)->first();

            return $school ?? false;
        }

        // 2. Subdomain-based resolution (direct URL access / bookmarks)
        $slug = $this->resolveSlugFromHost($request);
        if ($slug === null) {
            return null; // base domain → central access
        }

        $school = School::where('slug', $slug)
            ->where('is_active', true)
            ->where('is_provisioned', true)
            ->first();

        return $school ?? false;
    }

    /**
     * Extract the school slug from the subdomain.
     * stmarys.shulepay.nexoryatech.com → "stmarys"
     * shulepay.nexoryatech.com → null (central/superadmin domain)
     */
    private function resolveSlugFromHost(Request $request): ?string
    {
        $host = $request->getHost();
        $baseDomain = config('tenancy.central_domain', env('CENTRAL_DOMAIN', 'shulepay.nexoryatech.com'));

        if ($host === $baseDomain) {
            return null;
        }

        // An IP address (127.0.0.1, a server's own IP, a dev proxy rewriting Host) names no school;
        // reading "127.0.0.1" as the slug "127" made every such request 404 "School not found".
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }

        $suffix = '.'.$baseDomain;
        if (! str_ends_with($host, $suffix)) {
            // Localhost: stmarys.localhost → "stmarys"
            $parts = explode('.', $host);
            if (count($parts) >= 2 && $parts[0] !== 'www') {
                return $parts[0];
            }

            return null;
        }

        $slug = substr($host, 0, -strlen($suffix));

        return ($slug === '' || $slug === 'www') ? null : $slug;
    }

    private function checkSubscription(School $school): ?JsonResponse
    {
        // Superadmin can view any school regardless of subscription status.
        // auth('sanctum')->user() resolves from the Bearer token without requiring
        // the auth:sanctum middleware to have already run.
        $user = auth('sanctum')->user();
        if ($user && $user->hasRole('superadmin')) {
            return null;
        }

        $subscription = Subscription::where('school_id', $school->id)
            ->orderByDesc('id')
            ->first();

        if (! $subscription) {
            return response()->json([
                'message' => __('messages.no_active_subscription_found_for_this_school'),
                'code' => 'NO_SUBSCRIPTION',
            ], 402);
        }

        $now = now();

        if ($subscription->status === 'suspended' || $subscription->status === 'cancelled') {
            return response()->json([
                'message' => __('messages.your_school_subscription_has_been_suspended_please'),
                'code' => 'SUSPENDED',
            ], 402);
        }

        // Grace period: allow access but warn
        if ($subscription->status === 'grace' && $subscription->grace_ends_at && $now->isAfter($subscription->grace_ends_at)) {
            return response()->json([
                'message' => __('messages.your_grace_period_has_ended_please_renew'),
                'code' => 'GRACE_EXPIRED',
            ], 402);
        }

        // Expired but no grace set
        if ($subscription->status === 'active' && $subscription->expires_at && $now->isAfter($subscription->expires_at)) {
            return response()->json([
                'message' => __('messages.your_subscription_has_expired_please_renew_to'),
                'code' => 'EXPIRED',
                'expired_at' => $subscription->expires_at,
            ], 402);
        }

        // Trial expired
        if ($subscription->status === 'trial' && $subscription->trial_ends_at && $now->isAfter($subscription->trial_ends_at)) {
            return response()->json([
                'message' => __('messages.your_trial_has_ended_please_subscribe_to'),
                'code' => 'TRIAL_EXPIRED',
                'trial_ended_at' => $subscription->trial_ends_at,
            ], 402);
        }

        return null;
    }
}
