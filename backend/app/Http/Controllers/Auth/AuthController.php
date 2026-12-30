<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\LoginHistory;
use App\Models\School;
use App\Models\User;
use App\Services\TenancyManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Cookie;

class AuthController extends Controller
{
    // Highest privilege wins when a user has multiple Spatie roles
    private const ROLE_PRIORITY = [
        'superadmin', 'admin', 'accountant',
        'head_teacher', 'headmaster', 'academic_pri', 'academic_sec',
        'teacher_pri', 'teacher_sec', 'teacher',
        'parent',
    ];

    private function primaryRole(User $user): string
    {
        $names = $user->getRoleNames()->all();
        foreach (self::ROLE_PRIORITY as $role) {
            if (in_array($role, $names)) {
                return $role;
            }
        }

        return $names[0] ?? 'unknown';
    }

    /** Public endpoint --" returns schools list for login dropdown */
    public function schools(): JsonResponse
    {
        $schools = School::where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'level', 'settings']);

        return response()->json($schools->map(function ($school) {
            $branding = ($school->settings ?? [])['branding'] ?? [];
            $logoPath = $branding['logo_path'] ?? null;
            if ($logoPath) {
                $logoPath = preg_replace('#^public/#', '', $logoPath);
            }

            return [
                'id' => $school->id,
                'name' => $school->name,
                'slug' => $school->slug,
                'level' => $school->level instanceof \BackedEnum ? $school->level->value : $school->level,
                'branding' => [
                    'app_name' => $branding['app_name'] ?? $school->name,
                    'app_tagline' => $branding['app_tagline'] ?? null,
                    'logo_url' => $logoPath ? '/storage/'.$logoPath : null,
                ],
            ];
        }));
    }

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $tenancy = app(TenancyManager::class);
        $tenantSchool = null;

        // 1. Check central DB first for superadmin/owner accounts.
        //    Superadmins exist only in the central DB and must never be shadowed by a
        //    tenant account that happens to share the same email and password.
        if (Auth::attempt($request->only('email', 'password'))) {
            $centralUser = Auth::user();
            if ($centralUser->hasRole('superadmin')) {
                return $this->buildLoginResponse($request, $centralUser, null);
            }
            // Not a superadmin on central DB — log out and continue to tenant search
            // so the user's tenant identity (school staff account) wins instead.
            Auth::logout();
        }

        // 2. Search every provisioned school's tenant DB.
        //    School staff are only in the tenant DB, so we must check there before
        //    the central DB. If the same email exists in both (e.g. an admin who is
        //    also registered as staff in a school), the tenant identity wins —
        //    keeping the token in the tenant DB where subsequent requests expect it.
        $schools = School::where('is_active', true)
            ->where('is_provisioned', true)
            ->get(['id', 'database', 'slug']);

        foreach ($schools as $school) {
            $tenancy->initialize($school);

            if (Auth::attempt($request->only('email', 'password'))) {
                $tenantSchool = $school;
                break;
            }

            $tenancy->end();
        }

        if ($tenantSchool !== null) {
            return $this->buildLoginResponse($request, Auth::user(), $tenantSchool);
        }

        // 3. Fall back to central DB for non-superadmin central users (owner/admin).
        //    Ensure tenancy is ended so we query the central connection.
        $tenancy->end();

        if (Auth::attempt($request->only('email', 'password'))) {
            return $this->buildLoginResponse($request, Auth::user(), null);
        }

        // Record failed attempt — look up user in central DB for audit trail
        $centralUser = \DB::connection('mysql')
            ->table('users')
            ->where('email', $request->email)
            ->value('id');
        $this->recordLogin($centralUser, $request, 'failed');

        throw ValidationException::withMessages([
            'email' => ['Barua pepe au neno la siri si sahihi.'],
        ]);
    }

    private function buildLoginResponse(Request $request, User $user, ?School $tenantSchool): JsonResponse
    {
        if (! $user->is_active) {
            Auth::logout();
            $this->recordLogin($user->id, $request, 'failed');

            throw ValidationException::withMessages([
                'email' => ['Akaunti yako imezuiwa. Wasiliana na msimamizi.'],
            ]);
        }

        $this->recordLogin($user->id, $request, 'success');

        if ($user->{'2fa_enabled'}) {
            Auth::logout();

            return response()->json(['requires_2fa' => true, 'user_id' => $user->id]);
        }

        $token = $user->createToken('shulepay')->plainTextToken;

        // Tenant users have no school_id column — derive it from the resolved school.
        // Central DB users always get null so the frontend does NOT set X-School-Id
        // and all subsequent requests stay on the central DB where their token lives.
        $schoolId = $tenantSchool ? $tenantSchool->id : null;

        // allAccessibleSchoolIds() queries user_school_access on the default connection.
        // In tenant context that stub table is empty, so return the single school directly.
        $accessibleSchoolIds = $user->hasRole('superadmin')
            ? null
            : ($schoolId ? [$schoolId] : $user->allAccessibleSchoolIds());

        $sessionCookie = $this->makeSessionCookie($token);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $this->primaryRole($user),
                'school_id' => $schoolId,
                'permissions' => $user->effectivePermissions(),
                'accessible_school_ids' => $accessibleSchoolIds,
                'must_change_password' => (bool) $user->must_change_password,
            ],
        ])->withCookie($sessionCookie);
    }

    private function recordLogin(?int $userId, Request $request, string $status): void
    {
        if ($userId === null) {
            return; // tenant login_history.user_id is NOT NULL — skip unknown-user failures
        }

        try {
            LoginHistory::create([
                'user_id' => $userId,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'status' => $status,
                'attempted_at' => now(),
            ]);
        } catch (\Throwable) {
            // login_history is non-critical; never let a write failure break the login
        }
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        $cleared = $this->makeSessionCookie('', -1);

        return response()->json(['message' => __('messages.logged_out_successfully')])->withCookie($cleared);
    }

    private function makeSessionCookie(string $value, ?int $minutes = null): Cookie
    {
        // Default lifetime: SANCTUM_COOKIE_LIFETIME env (minutes), fallback 10080 (7 days).
        // This is separate from SESSION_LIFETIME (which governs the PHP session, not API tokens).
        $lifetime = $minutes ?? (int) env('SANCTUM_COOKIE_LIFETIME', 10080);

        return cookie(
            name: 'shulepay_session',
            value: $value,
            minutes: $lifetime,
            path: '/',
            domain: config('session.domain'),   // null locally; set SESSION_DOMAIN in prod
            secure: app()->environment('production'),
            httpOnly: true,
            raw: false,
            sameSite: 'lax',
        );
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        // tenant_school is set by InitializeTenancy when a school context is active.
        // Tenant users have no school_id column, so we fall back to the active school.
        $activeSchool = $request->attributes->get('tenant_school');
        $schoolId = $user->school_id ?? $activeSchool?->id;

        $user->load('school'); // School has $connection='mysql' — always resolves from central DB
        $school = $user->school ?? $activeSchool;

        $accessibleSchoolIds = $user->hasRole('superadmin')
            ? null
            : ($schoolId ? [$schoolId] : $user->allAccessibleSchoolIds());

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $this->primaryRole($user),
            'school_id' => $schoolId,
            'school' => $school ? [
                'id' => $school->id,
                'name' => $school->name,
                'level' => $school->level instanceof \BackedEnum ? $school->level->value : $school->level,
            ] : null,
            'permissions' => $user->effectivePermissions(),
            'accessible_school_ids' => $accessibleSchoolIds,
            'must_change_password' => (bool) $user->must_change_password,
        ]);
    }
}
