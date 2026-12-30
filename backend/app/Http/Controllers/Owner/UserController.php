<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Mail\UserAccountCreated;
use App\Models\School;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    // Roles any school level can use
    private const ROLES_ALL = ['accountant'];

    // Owner role --" only superadmin may assign this
    private const ROLES_SUPERADMIN_ONLY = ['admin'];

    // Roles restricted to primary schools only
    private const ROLES_PRIMARY = ['teacher_pri', 'academic_pri', 'head_teacher'];

    // Roles restricted to secondary schools only
    private const ROLES_SECONDARY = ['teacher_sec', 'academic_sec', 'headmaster'];

    private function allAllowedRoles(): array
    {
        $roles = array_merge(self::ROLES_ALL, self::ROLES_PRIMARY, self::ROLES_SECONDARY);

        // Superadmin can also assign/view the owner role
        if (auth()->user()?->hasRole('superadmin')) {
            $roles = array_merge(self::ROLES_SUPERADMIN_ONLY, $roles);
        }

        return $roles;
    }

    /** Roles the current auth user may assign to others. */
    private function assignableRoles(): array
    {
        // Owner can assign all roles EXCEPT owner itself (only superadmin can do that)
        $roles = array_merge(self::ROLES_ALL, self::ROLES_PRIMARY, self::ROLES_SECONDARY);

        if (auth()->user()?->hasRole('superadmin')) {
            $roles = array_merge(self::ROLES_SUPERADMIN_ONLY, $roles);
        }

        return $roles;
    }

    private function validateRoleForSchool(string $role, int $schoolId): void
    {
        $school = School::find($schoolId);
        $level = $school?->level?->value;

        if (in_array($role, self::ROLES_PRIMARY) && $level !== 'primary') {
            throw ValidationException::withMessages([
                'role' => "Role '$role' is only allowed for primary schools.",
            ]);
        }

        if (in_array($role, self::ROLES_SECONDARY) && $level !== 'secondary') {
            throw ValidationException::withMessages([
                'role' => "Role '$role' is only allowed for secondary schools.",
            ]);
        }
    }

    /**
     * GET /users/roles?school_id=X
     * Returns assignable roles filtered by school level and caller's own role.
     */
    public function roles(Request $request): JsonResponse
    {
        $schoolId = $request->integer('school_id', 0);
        $school = $schoolId
            ? School::find($schoolId)
            : (app()->bound('active_school') ? app('active_school') : null);
        $level = $school?->level?->value ?? 'primary';

        $isSuperadmin = auth()->user()?->hasRole('superadmin');

        $all = [
            ['value' => 'admin',        'label' => 'School Admin / Director',        'levels' => ['primary', 'secondary'], 'superadmin_only' => true],
            ['value' => 'accountant',   'label' => 'Accountant',                     'levels' => ['primary', 'secondary'], 'superadmin_only' => false],
            ['value' => 'head_teacher', 'label' => 'Head Teacher',                   'levels' => ['primary'],              'superadmin_only' => false],
            ['value' => 'headmaster',   'label' => 'Headmaster / Headmistress',      'levels' => ['secondary'],            'superadmin_only' => false],
            ['value' => 'academic_pri', 'label' => 'Academic Coordinator (Primary)', 'levels' => ['primary'],              'superadmin_only' => false],
            ['value' => 'academic_sec', 'label' => 'Academic Coordinator (Sec)',     'levels' => ['secondary'],            'superadmin_only' => false],
            ['value' => 'teacher_pri',  'label' => 'Class Teacher (Primary)',        'levels' => ['primary'],              'superadmin_only' => false],
            ['value' => 'teacher_sec',  'label' => 'Class Teacher (Secondary)',      'levels' => ['secondary'],            'superadmin_only' => false],
        ];

        $roles = collect($all)
            ->filter(fn ($r) => in_array($level, $r['levels']))
            ->filter(fn ($r) => ! $r['superadmin_only'] || $isSuperadmin)
            ->map(fn ($r) => ['value' => $r['value'], 'label' => $r['label']])
            ->values();

        return response()->json($roles);
    }

    public function index(Request $request): JsonResponse
    {
        // Tenant context: all users in this DB belong to this school — no school_id filter needed.
        // Exclude guardian placeholder emails regardless of any erroneously assigned role.
        $users = User::with('roles')
            ->whereHas('roles', fn ($q) => $q->whereIn('name', $this->allAllowedRoles()))
            ->where('email', 'not like', '%@guardian.local')
            ->where('email', 'not like', '%@guardian.com')
            ->orderBy('name')
            ->paginate(100);

        return response()->json($users);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'phone' => 'nullable|string|max:20',
            'role' => 'required|string|in:'.implode(',', $this->assignableRoles()),
        ]);

        $activeSchool = app()->bound('active_school') ? app('active_school') : null;
        $this->validateRoleForSchool($data['role'], $activeSchool?->id);

        $tempPassword = 'SHULEPAY';

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($tempPassword),
            'must_change_password' => true,
            'phone' => $data['phone'] ?? null,
        ]);

        $user->syncRoles([$data['role']]);

        AuditLogger::log('user_created', $user, [
            'after' => ['name' => $user->name, 'email' => $user->email, 'role' => $data['role']],
        ]);

        // Send login credentials to the user's email
        try {
            $roleLabels = [
                'accountant' => 'Accountant',
                'head_teacher' => 'Head Teacher',
                'headmaster' => 'Headmaster / Headmistress',
                'academic_pri' => 'Academic Coordinator',
                'academic_sec' => 'Academic Coordinator',
                'teacher_pri' => 'Class Teacher',
                'teacher_sec' => 'Class Teacher',
            ];

            Mail::to($user->email)->send(new UserAccountCreated(
                userName: $user->name,
                schoolName: $activeSchool?->name ?? config('app.name'),
                role: $roleLabels[$data['role']] ?? ucfirst($data['role']),
                userEmail: $user->email,
                tempPassword: $tempPassword,
                loginUrl: rtrim(config('app.url'), '/'),
            ));
        } catch (\Throwable $e) {
            Log::warning("[UserController] Credentials email failed for {$user->email}: {$e->getMessage()}");
        }

        return response()->json($user->load('roles'), 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        // Route model binding resolves before InitializeTenancy — re-fetch from the
        // now-correct (tenant) connection using the ID that came in through the URL.
        $user = User::findOrFail($user->getKey());

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => 'sometimes|required|email|unique:users,email,'.$user->id,
            'password' => 'sometimes|required|string|min:8',
            'phone' => 'nullable|string|max:20',
            'role' => 'sometimes|required|string|in:'.implode(',', $this->assignableRoles()),
        ]);

        $before = $user->only(['name', 'email']);

        $user->fill(array_filter([
            'name' => $data['name'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
        ], fn ($v) => $v !== null));

        if (isset($data['password'])) {
            $user->password = Hash::make($data['password']);
            $user->must_change_password = true;
        }

        $user->save();

        if (isset($data['role'])) {
            $activeSchool = app()->bound('active_school') ? app('active_school') : null;
            $this->validateRoleForSchool($data['role'], $activeSchool?->id);
            $user->syncRoles([$data['role']]);
        }

        AuditLogger::log('user_updated', $user, [
            'before' => $before,
            'after' => $user->fresh()->only(['name', 'email']),
        ]);

        return response()->json($user->load('roles'), 200);
    }

    public function destroy(User $user): JsonResponse
    {
        // Route model binding resolves before InitializeTenancy — re-fetch from the
        // now-correct (tenant) connection using the ID that came in through the URL.
        $user = User::findOrFail($user->getKey());

        $authEmail = auth()->user()?->email;
        if ($authEmail && $authEmail === $user->email) {
            return response()->json(['message' => __('messages.cannot_delete_your_own_account')], 422);
        }

        AuditLogger::log('user_deleted', $user, [
            'before' => $user->only(['name', 'email']),
        ]);

        $user->delete();

        return response()->json(null, 204);
    }
}
