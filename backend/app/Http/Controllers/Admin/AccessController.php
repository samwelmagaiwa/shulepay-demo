<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Superadmin\RolePermissionController;
use App\Models\User;
use App\Services\Access\PermissionEnforcement;
use App\Services\AuditLogger;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Access control for ONE school, for its owner (and the platform superadmin working inside it):
 * what each staff role may do, and per-person grants and restrictions.
 *
 * The owner can never hand out what belongs to the platform: school management and cross-school
 * access. The owner's own role and the superadmin's are not editable here, and nobody changes
 * their own access. The superadmin keeps the platform-wide pages under /superadmin.
 */
class AccessController extends Controller
{
    /** Roles a school cannot edit: the owner's own and the platform's. */
    private const SYSTEM_ROLES = ['superadmin', 'admin'];

    /** Permission groups that stay with the platform. */
    private const PLATFORM_GROUPS = ['Schools', 'Access'];

    /** @return array<string, list<string>> every permission a school owner may grant, by module */
    public static function delegatable(): array
    {
        return collect(RolePermissionController::allPermissions())->except(self::PLATFORM_GROUPS)->all();
    }

    private static function delegatableFlat(): array
    {
        return collect(self::delegatable())->flatten()->all();
    }

    /**
     * What to store when the school submits $incoming for something that currently holds $existing.
     * Anything outside the school's list (old permission names, platform-only grants) stays exactly as
     * it is, because the school cannot see or change it; the rest follows what was submitted.
     * Returns null when the submission tries to GIVE something the school may not give.
     *
     * @return list<string>|null
     */
    private static function reconcile(array $incoming, array $existing): ?array
    {
        $allowed = self::delegatableFlat();
        $kept = array_values(array_diff($existing, $allowed));
        $requested = array_values(array_diff($incoming, $kept));

        if (array_diff($requested, $allowed)) {
            return null;
        }

        return array_values(array_unique([...$requested, ...$kept]));
    }

    private function actorIsSuperadmin(): bool
    {
        return (bool) auth()->user()?->hasRole('superadmin');
    }

    /** Roles are per school only in a school's own database; in the shared one they are common to every school. */
    private function canEditRoles(): bool
    {
        return Tenant::active() || $this->actorIsSuperadmin();
    }

    private function ensurePermissionsExist(): void
    {
        foreach (self::delegatableFlat() as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
    }

    /** GET /access/roles */
    public function roles(): JsonResponse
    {
        $this->ensurePermissionsExist();

        $roles = Role::with('permissions')->whereNotIn('name', self::SYSTEM_ROLES)->orderBy('name')->get()
            ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'permissions' => $r->permissions->pluck('name')->values()]);

        return response()->json([
            'roles' => $roles,
            'all_permissions' => self::delegatable(),
            'all_flat' => self::delegatableFlat(),
            'can_edit_roles' => $this->canEditRoles(),
            'enforce' => PermissionEnforcement::enabled(),
            'can_enforce' => Tenant::active(),
        ]);
    }

    /** PUT /access/enforcement — the school's switch for making permission ticks binding (off by default) */
    public function setEnforcement(Request $request): JsonResponse
    {
        $data = $request->validate(['enforce' => ['required', 'boolean']]);
        $school = Tenant::school();
        if (! Tenant::active() || ! $school) {
            return response()->json(['message' => __('messages.access_enforce_unavailable')], 422);
        }

        if ($data['enforce']) {
            PermissionEnforcement::ensureSeeded();
        }
        $settings = $school->fresh()->settings ?? [];
        $settings['access'] = array_merge((array) ($settings['access'] ?? []), ['enforce' => (bool) $data['enforce']]);
        $school->update(['settings' => $settings]);

        AuditLogger::log('permission_enforcement_changed', null, [
            'enforce' => (bool) $data['enforce'],
            'updated_by' => auth()->user()->name,
        ]);

        return response()->json(['enforce' => (bool) $data['enforce']]);
    }

    /** PUT /access/roles/{role}/permissions */
    public function syncRolePermissions(Request $request, Role $role): JsonResponse
    {
        if (in_array($role->name, self::SYSTEM_ROLES, true)) {
            return response()->json(['message' => __('messages.access_role_protected')], 403);
        }
        if (! $this->canEditRoles()) {
            return response()->json(['message' => __('messages.access_roles_shared')], 403);
        }

        $data = $request->validate(['permissions' => ['present', 'array'], 'permissions.*' => ['string']]);
        $before = $role->permissions->pluck('name')->sort()->values()->all();
        $final = self::reconcile($data['permissions'], $before);
        if ($final === null) {
            return response()->json(['message' => __('messages.access_not_grantable')], 422);
        }

        $this->ensurePermissionsExist();
        $role->syncPermissions($final);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $after = $role->fresh()->permissions->pluck('name')->sort()->values()->all();

        AuditLogger::log('role_permissions_updated', null, [
            'role' => $role->name,
            'added' => array_values(array_diff($after, $before)),
            'removed' => array_values(array_diff($before, $after)),
            'updated_by' => auth()->user()->name,
        ]);

        return response()->json(['id' => $role->id, 'name' => $role->name, 'permissions' => $after]);
    }

    /** GET /access/users — the school's staff (never the superadmin) */
    public function users(Request $request): JsonResponse
    {
        $query = User::with(['roles', 'permissions'])->whereDoesntHave('roles', fn ($q) => $q->where('name', 'superadmin'))->orderBy('name');

        // In the shared database several schools live side by side.
        if (! Tenant::active() && ($school = Tenant::school())) {
            $query->where('school_id', $school->id);
        }
        if ($request->filled('role')) {
            $query->whereHas('roles', fn ($q) => $q->where('name', $request->string('role')));
        }
        if ($request->filled('search')) {
            $term = $request->string('search');
            $query->where(fn ($q) => $q->where('name', 'like', "%{$term}%")->orWhere('email', 'like', "%{$term}%"));
        }

        return response()->json($query->paginate(min((int) $request->input('per_page', 25), 200)));
    }

    /** PUT /access/users/{user}/permissions — grants on top of the role, and things taken away from this one person */
    public function syncUserPermissions(Request $request, User $user): JsonResponse
    {
        // Compared by e-mail, not id: the owner lives in the central database and staff in the school's own,
        // so two different people can share an id.
        if (strcasecmp((string) auth()->user()?->email, (string) $user->email) === 0) {
            return response()->json(['message' => __('messages.access_not_yourself')], 422);
        }
        if ($user->hasRole('superadmin') || ($user->hasRole('admin') && ! $this->actorIsSuperadmin())) {
            return response()->json(['message' => __('messages.access_owner_protected')], 403);
        }
        if (! Tenant::active() && Tenant::school() && (int) $user->school_id !== (int) Tenant::school()->id) {
            abort(404);
        }

        $data = $request->validate([
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string'],
            'forbidden_permissions' => ['nullable', 'array'],
            'forbidden_permissions.*' => ['string'],
        ]);
        $grant = self::reconcile($data['permissions'], $user->getDirectPermissions()->pluck('name')->all());
        $forbid = self::reconcile(array_values(array_unique($data['forbidden_permissions'] ?? [])), (array) ($user->forbidden_permissions ?? []));

        if ($grant === null || $forbid === null) {
            return response()->json(['message' => __('messages.access_not_grantable')], 422);
        }
        if (array_intersect($grant, $forbid)) {
            return response()->json(['message' => __('messages.access_conflict')], 422);
        }

        $this->ensurePermissionsExist();
        $user->syncPermissions($grant);
        $user->update(['forbidden_permissions' => $forbid]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        AuditLogger::log('user_permissions_updated', $user, [
            'permissions' => $grant,
            'forbidden_permissions' => $forbid,
            'updated_by' => auth()->user()->name,
        ]);

        $user->refresh()->load(['roles', 'permissions']);

        return response()->json(array_merge($user->toArray(), ['forbidden_permissions' => $user->forbidden_permissions ?? []]));
    }
}
