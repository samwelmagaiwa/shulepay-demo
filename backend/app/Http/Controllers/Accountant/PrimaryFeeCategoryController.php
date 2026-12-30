<?php

namespace App\Http\Controllers\Accountant;

use App\Http\Controllers\Controller;
use App\Models\PrimaryFeeCategory;
use App\Services\AuditLogger;
use App\Support\FeeEditUnlock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class PrimaryFeeCategoryController extends Controller
{
    /**
     * The 4 fixed categories every school configures amounts for — this list
     * (not the DB) is the source of truth for which categories exist, since
     * new schools have no rows yet and still need to see all 4 to fill in.
     */
    private const CATEGORIES = ['day_transport_food', 'hostel', 'day_food_only', 'day_none'];

    /**
     * The two class tiers the school prices separately. Order matters here —
     * it's the order both the admin page and the registration form render.
     */
    private const TIERS = ['std_4_6', 'std_1_3'];

    public function index(Request $request): JsonResponse
    {
        // In tenant mode the DB is already scoped to this school (no school_id column).
        // In central mode filter by the active school's ID.
        $inTenant = app()->bound('tenancy.initialized');
        $schoolId = $inTenant ? null : $this->activeSchoolId($request);

        $query = $inTenant
            ? PrimaryFeeCategory::query()
            : PrimaryFeeCategory::allSchools()->when($schoolId, fn ($q) => $q->where('school_id', $schoolId));

        $existing = $query->get()->groupBy('class_tier');

        $tiers = [];
        foreach (self::TIERS as $tier) {
            $existingForTier = ($existing[$tier] ?? collect())->keyBy('category');
            $tiers[$tier] = array_map(fn ($category) => [
                'category' => $category,
                'amount_cents' => $existingForTier[$category]->amount_cents
                    ?? PrimaryFeeCategory::DEFAULT_AMOUNTS_CENTS[$tier][$category],
            ], self::CATEGORIES);
        }

        return response()->json(['tiers' => $tiers]);
    }

    /**
     * POST /primary-fee-categories/unlock — the account holder proves who they are before the
     * fees can be changed. Wrong passwords are logged; the route is throttled.
     */
    public function unlock(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'string', 'max:255']]);

        $user = $request->user();

        if (! Hash::check($request->string('password')->toString(), $user->password)) {
            Log::warning('[PrimaryFees] wrong password when unlocking', ['user_id' => $user->id, 'ip' => $request->ip()]);

            return response()->json([
                'message' => __('messages.incorrect_password'),
                'errors' => ['password' => [__('messages.incorrect_password')]],
            ], 422);
        }

        FeeEditUnlock::grant($request);

        return response()->json(['unlocked_until' => now()->addMinutes(FeeEditUnlock::MINUTES)->toIso8601String()]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            // The user has been asked "are you sure?" and said yes.
            'confirm' => ['accepted'],
            'tiers' => 'required|array',
            'tiers.*' => 'array',
            'tiers.*.*.category' => ['required', 'string', 'in:'.implode(',', self::CATEGORIES)],
            // Up to TZS 1,000,000,000: far above any school fee, far below what would overflow.
            'tiers.*.*.amount_cents' => 'required|integer|min:0|max:100000000000',
        ]);

        $inTenant = app()->bound('tenancy.initialized');
        $schoolId = $inTenant ? null : $this->activeSchoolId($request);

        if (! $inTenant) {
            abort_if(! $schoolId, 422, __('messages.no_active_school_selected'));
        }

        // Spent only after the request is known to be well formed, so a typo does not cost the pass.
        if (! FeeEditUnlock::spend($request)) {
            return response()->json([
                'message' => __('messages.fee_password_required'),
                'code' => 'PASSWORD_REQUIRED',
            ], 403);
        }

        $before = $this->index($request)->getData(true)['tiers'];

        // All amounts change or none do.
        DB::transaction(fn () => $this->saveAmounts($data['tiers'], $inTenant, $schoolId));

        $response = $this->index($request);
        $this->auditChanges($before, $response->getData(true)['tiers']);

        return $response;
    }

    private function saveAmounts(array $tiers, bool $inTenant, ?int $schoolId): void
    {
        foreach ($tiers as $tier => $rows) {
            if (! in_array($tier, self::TIERS, true)) {
                continue;
            }
            foreach ($rows as $row) {
                if ($inTenant) {
                    PrimaryFeeCategory::updateOrCreate(
                        ['class_tier' => $tier, 'category' => $row['category']],
                        ['amount_cents' => $row['amount_cents']]
                    );
                } else {
                    PrimaryFeeCategory::allSchools()->updateOrCreate(
                        ['school_id' => $schoolId, 'class_tier' => $tier, 'category' => $row['category']],
                        ['amount_cents' => $row['amount_cents']]
                    );
                }
            }
        }
    }

    /** One audit entry listing only the amounts that actually changed. */
    private function auditChanges(array $before, array $after): void
    {
        $changes = ['before' => [], 'after' => []];

        foreach ($after as $tier => $rows) {
            $old = collect($before[$tier] ?? [])->pluck('amount_cents', 'category');
            foreach ($rows as $row) {
                $was = $old[$row['category']] ?? null;
                if ($was !== $row['amount_cents']) {
                    $changes['before']["{$tier}.{$row['category']}"] = $was;
                    $changes['after']["{$tier}.{$row['category']}"] = $row['amount_cents'];
                }
            }
        }

        if ($changes['after']) {
            AuditLogger::log('primary_fees.updated', null, $changes);
        }
    }

    private function activeSchoolId(Request $request): ?int
    {
        if ($request->filled('school_id')) {
            return $request->integer('school_id');
        }

        return app()->bound('active_school') ? app('active_school')?->id : null;
    }
}
