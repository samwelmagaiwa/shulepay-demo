<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Services\Reporting\ClassFeeCollection;
use App\Services\Reporting\DashboardService;
use App\Support\DashboardPrivacy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class DashboardController extends Controller
{
    public function __construct(private DashboardService $service) {}

    public function stats(Request $request): JsonResponse
    {
        // In tenant mode the school ID is still used for the cache key so each school
        // gets its own bucket, but the service receives null because tenant tables carry
        // no school_id column.  Outside tenant mode the resolved ID is used for both.
        if ($this->isTenantMode()) {
            $tenantSchool = $request->attributes->get('tenant_school')
                ?? (app()->bound('tenancy.school') ? app('tenancy.school') : null);
            $schoolId = $tenantSchool?->id;
            $serviceSchoolId = null;
        } else {
            $schoolId = $this->schoolId($request);
            $serviceSchoolId = $schoolId;
        }

        $cacheKey = 'dashboard_stats_'.($schoolId ?: 'all').'_'.now()->format('Ymd');
        $stats = Cache::remember($cacheKey, 120, fn () => $this->service->stats($serviceSchoolId));

        // Money figures are withheld here rather than hidden in the browser, so a
        // locked dashboard has nothing to recover from the network response.
        if (DashboardPrivacy::isLocked($request->user())) {
            $stats = DashboardPrivacy::redact($stats);
        }

        return response()->json($stats);
    }

    /**
     * Students behind the dashboard's "Not linked to a class" figure. Read only.
     *
     * Money, so it obeys the same privacy lock as the stats it explains:
     * a locked dashboard must not be readable through a side endpoint.
     */
    public function unassignedFees(Request $request, ClassFeeCollection $collection): JsonResponse
    {
        $user = $request->user();

        if (DashboardPrivacy::isLocked($user)) {
            return response()->json(['message' => __('messages.dashboard_figures_are_locked'), 'locked' => true], 423);
        }

        return response()->json($collection->unassigned($this->schoolId($request)));
    }

    /** The school in view: explicit parameter, then header, then the user's own. */
    private function schoolId(Request $request): ?int
    {
        // A tenant database is one school and its tables have no school_id to filter on.
        if ($this->isTenantMode()) {
            return null;
        }

        $id = $request->integer('school_id')
            ?: (int) $request->header('X-School-Id')
            ?: ($request->attributes->get('tenant_school')?->id ?? $request->user()->school_id);

        return $id ?: null;
    }
}
