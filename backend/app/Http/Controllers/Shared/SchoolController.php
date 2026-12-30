<?php

namespace App\Http\Controllers\Shared;

use App\Http\Controllers\Controller;
use App\Http\Requests\School\StoreSchoolRequest;
use App\Http\Requests\School\UpdateSchoolRequest;
use App\Http\Resources\SchoolResource;
use App\Models\School;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SchoolController extends Controller
{
    /** GET /api/schools — returns only schools the authenticated user can access */
    public function index(Request $request): JsonResponse
    {
        $user = auth()->user();
        $query = School::withCount('enrollments');

        if (! $request->boolean('all')) {
            $query->where('is_active', true);
        }

        if ($request->filled('search')) {
            $q = '%'.$request->search.'%';
            $query->where(fn ($w) => $w->where('name', 'like', $q)->orWhere('code', 'like', $q));
        }

        // Superadmin sees every school; others are restricted to their accessible set
        if ($user && ! $user->hasRole('superadmin')) {
            $ids = $user->allAccessibleSchoolIds();
            if (! empty($ids)) {
                $query->whereIn('id', $ids);
            } elseif ($user->school_id) {
                // No explicit multi-school grants — only their primary school
                $query->where('id', $user->school_id);
            } else {
                // Tenant user: school_id lives on the tenancy context, not the user model
                $tenantSchool = app()->bound('active_school') ? app('active_school') : null;
                if ($tenantSchool) {
                    $query->where('id', $tenantSchool->id);
                } else {
                    $query->whereRaw('0 = 1');
                }
            }
        }

        $schools = $query->orderBy('name')->get();

        return response()->json(SchoolResource::collection($schools));
    }

    /** GET /api/schools/{school} */
    public function show(School $school): JsonResponse
    {
        $school->loadCount('enrollments');

        return response()->json(new SchoolResource($school));
    }

    /** POST /api/schools — owner only */
    public function store(StoreSchoolRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['slug'] = Str::slug($data['name']);

        // Auto-generate registration number if not provided
        if (empty($data['registration_number'])) {
            $data['registration_number'] = $this->generateRegNumber($data['name'], $data['level']);
        }

        // Ensure slug uniqueness
        $base = $data['slug'];
        $count = 1;
        while (School::where('slug', $data['slug'])->exists()) {
            $data['slug'] = $base.'-'.$count++;
        }

        if ($request->hasFile('logo')) {
            $data['logo'] = $request->file('logo')->store('logos', 'public');
        }

        $school = School::create($data);

        AuditLogger::log('school.created', $school, $data);

        return response()->json(new SchoolResource($school), 201);
    }

    /** PUT /PATCH /api/schools/{school} — owner only */
    public function update(UpdateSchoolRequest $request, School $school): JsonResponse
    {
        $data = $request->validated();

        if ($request->hasFile('logo')) {
            // Remove old logo
            if ($school->logo) {
                Storage::disk('public')->delete($school->logo);
            }
            $data['logo'] = $request->file('logo')->store('logos', 'public');
        }

        // Re-slug if name changed
        if (isset($data['name']) && $data['name'] !== $school->name) {
            $base = Str::slug($data['name']);
            $slug = $base;
            $count = 1;
            while (School::where('slug', $slug)->where('id', '!=', $school->id)->exists()) {
                $slug = $base.'-'.$count++;
            }
            $data['slug'] = $slug;
        }

        $before = $school->toArray();
        $school->update($data);

        AuditLogger::log('school.updated', $school, ['before' => $before, 'after' => $data]);

        return response()->json(new SchoolResource($school->fresh()->loadCount('enrollments')));
    }

    /**
     * DELETE /api/schools/{school}
     *
     * Requires confirm_name body param matching the school name (case-insensitive).
     *
     * • School with students  → soft-deactivate only; tenant DB kept.
     * • School with no data   → full purge:
     *     1. Revoke all Sanctum tokens of school users
     *     2. Delete school users from central DB
     *     3. Delete school record (cascades FKs: subscriptions, enrollments,
     *        academic_years, classes, fee_structures, invoices, payments,
     *        user_school_access, expenses, payroll, assets, sms_logs …)
     *     4. DROP tenant database (DDL outside transaction — MySQL DDL
     *        causes implicit commit so it cannot be rolled back anyway)
     *     5. Remove uploaded logo from storage
     */
    public function destroy(Request $request, School $school): JsonResponse
    {
        $confirmed = trim($request->input('confirm_name', ''));
        if (strcasecmp($confirmed, $school->name) !== 0) {
            return response()->json([
                'message' => __('messages.confirmation_name_does_not_match_type_the'),
            ], 422);
        }

        // If the school has any student enrollments, never purge — only deactivate
        if ($school->enrollments()->exists()) {
            $school->update(['is_active' => false]);
            AuditLogger::log('school.deactivated', $school, ['reason' => 'has_students']);

            return response()->json([
                'message' => __('messages.school_deactivated_has_existing_students_tenant_database'),
                'purged' => false,
            ]);
        }

        // Snapshot before any deletion (used for audit log and logo cleanup)
        $snapshot = $school->only(['id', 'name', 'slug', 'database', 'logo', 'code']);
        $dbName = $school->database;
        $logo = $school->logo;

        // ── Step 1-3: delete users + school record inside a transaction ──────
        DB::transaction(function () use ($school) {
            // Collect school user IDs before deletion
            $userIds = User::where('school_id', $school->id)->pluck('id');

            if ($userIds->isNotEmpty()) {
                // Revoke all Sanctum tokens so active sessions are immediately invalidated
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', User::class)
                    ->whereIn('tokenable_id', $userIds)
                    ->delete();

                // Delete users (also cascades user_school_access via FK)
                User::whereIn('id', $userIds)->delete();
            }

            // Delete school — DB cascade handles:
            // subscriptions, academic_years, school_classes, fee_structures,
            // invoices, payments, enrollments, user_school_access, sms_logs,
            // expenses, petty_cash_entries, employees, payroll_entries,
            // supplier_payments, assets, budgets, vehicles, subjects, exams, attendances
            $school->delete();
        });

        // ── Step 4: DROP tenant database (DDL — must be outside transaction) ─
        //
        // Four-layer safety check before any DROP:
        //   1. Sanitise to [a-z0-9_] — prevents backtick/SQL injection
        //   2. Must match exactly "tenant_{slug}" derived from THIS school's slug
        //      — rules out any value that doesn't belong to this school
        //   3. Must NOT equal the central DB name — extra guard against misconfiguration
        //   4. Confirm the database actually exists in MySQL before issuing DROP
        $tenantDropped = false;
        if ($dbName) {
            $safe = preg_replace('/[^a-z0-9_]/', '', strtolower($dbName));

            // Build the expected name from the school's own slug
            $expectedDb = 'tenant_'.preg_replace('/[^a-z0-9_]/', '_', strtolower($school->slug ?? ''));

            // Central DB name from config (never drop this)
            $centralDb = config('database.connections.mysql.database', '');

            $safeToDropChecks = [
                $safe !== '',                         // not empty after sanitise
                strlen($safe) > strlen('tenant_'),   // more than just the prefix
                $safe === $expectedDb,                // matches this school's expected DB name
                $safe !== strtolower($centralDb),     // not the central database
                str_starts_with($safe, 'tenant_'),   // still starts with tenant_
            ];

            if (! in_array(false, $safeToDropChecks, true)) {
                // Verify database actually exists before issuing DROP
                $exists = DB::select(
                    'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?',
                    [$safe]
                );

                if (! empty($exists)) {
                    DB::statement("DROP DATABASE `{$safe}`");
                    $tenantDropped = true;
                }
            }
        }

        // ── Step 5: remove uploaded logo ─────────────────────────────────────
        if ($logo) {
            Storage::disk('public')->delete($logo);
        }

        AuditLogger::log('school.purged', null, array_merge($snapshot, [
            'tenant_db_dropped' => $tenantDropped,
            'purged_by' => auth()->user()->name,
        ]));

        return response()->json([
            'message' => "School \"{$snapshot['name']}\" has been permanently deleted.",
            'purged' => true,
            'tenant_db_dropped' => $tenantDropped,
        ]);
    }

    /**
     * Generate registration number:
     *   Primary:   PRM/{ABBREV}/{SEQ:4}/{YEAR}
     *   Secondary: SEC/{ABBREV}/{SEQ:4}/{YEAR}
     *
     * Abbreviation = remove vowels & stop-words from school name, uppercase, max 8 chars.
     */
    private function generateRegNumber(string $name, string $level): string
    {
        $prefix = strtoupper($level) === 'SECONDARY' ? 'SEC' : 'PRM';

        // Strip stop-words, keep significant words
        $stopWords = ['school', 'primary', 'secondary', 'st', 'saint', 'ya', 'the', 'of', 'and', 'la', 'da'];
        $words = preg_split('/[\s.]+/', strtolower($name));
        $significant = array_filter($words, fn ($w) => $w && ! in_array(rtrim($w, '.'), $stopWords));

        // Remove vowels from each word, uppercase, join
        $abbrev = implode('', array_map(fn ($w) => preg_replace('/[aeiou]/i', '', $w), $significant));
        $abbrev = strtoupper(substr($abbrev, 0, 8));
        if (! $abbrev) {
            $abbrev = strtoupper(substr(preg_replace('/\s+/', '', $name), 0, 6));
        }

        // Sequential number among schools with same prefix
        $year = now()->year;
        $seq = School::where('registration_number', 'like', "{$prefix}/%/{$year}")->count() + 1;

        return sprintf('%s/%s/%04d/%d', $prefix, $abbrev, $seq, $year);
    }

    /** PATCH /api/schools/{school}/toggle-status — owner only */
    public function toggleStatus(School $school): JsonResponse
    {
        $school->update(['is_active' => ! $school->is_active]);
        AuditLogger::log('school.status_toggled', $school, ['is_active' => $school->is_active]);

        return response()->json(new SchoolResource($school));
    }
}
