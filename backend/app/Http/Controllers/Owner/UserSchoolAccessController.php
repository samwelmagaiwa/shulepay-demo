<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TenancyManager;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Multi-school access is a platform concept: accounts, grants and schools live in the
 * central database. Only a central account may manage it.
 *
 * `{user}` means different things depending on where the request comes from: inside a
 * school (tenancy initialised) it is an id in that school's own users table, otherwise a
 * central id. The same number is a different person in each, so a school's user is always
 * matched to the central account by email, never by id.
 */
class UserSchoolAccessController extends Controller
{
    /** GET /user-school-access/{user} — list the schools a person can access */
    public function show(int $user): JsonResponse
    {
        $actor = $this->centralActor();
        $target = $this->centralAccount($actor, $user);

        if (! $target) {
            return response()->json([
                'central_account' => false,
                'user_id' => null,
                'all_schools' => false,
                'primary_school_id' => null,
                'has_multi_school' => false,
                'accessible_schools' => [],
            ]);
        }

        $schools = $this->grantedSchools($actor, $target);

        return response()->json([
            'central_account' => true,
            'user_id' => $target->id,
            'all_schools' => $target->isSuperAdmin(),
            'primary_school_id' => $target->school_id,
            'has_multi_school' => $this->hasMultiSchool($target),
            'accessible_schools' => $schools,
        ]);
    }

    /** POST /user-school-access — grant access to a school */
    public function grant(Request $request): JsonResponse
    {
        // `grant_school_id`, not `school_id`: InitializeTenancy strips the latter from every
        // request made inside a school.
        $data = $request->validate([
            'user_id' => 'required|integer|min:1',
            'grant_school_id' => 'required|integer|exists:mysql.schools,id',
        ]);

        $actor = $this->centralActor();
        $target = $this->centralAccount($actor, (int) $data['user_id']);
        abort_unless($target, 422, __('messages.school_access_needs_central_account'));

        $school = School::findOrFail($data['grant_school_id']);
        $this->authorizeSchool($actor, $school);

        $mysql = $this->central();

        DB::connection($mysql->getName())->transaction(function () use ($mysql, $target, $school) {
            // Remove multi_school from forbidden_permissions if present
            $forbidden = $target->forbidden_permissions ?? [];
            if (in_array('multi_school', $forbidden, true)) {
                $mysql->table('users')
                    ->where('id', $target->id)
                    ->update(['forbidden_permissions' => json_encode(array_values(array_diff($forbidden, ['multi_school'])))]);
            }

            $permId = $mysql->table('permissions')->where('name', 'multi_school')->where('guard_name', 'web')->value('id')
                ?? $mysql->table('permissions')->insertGetId([
                    'name' => 'multi_school', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now(),
                ]);

            $mysql->table('model_has_permissions')->insertOrIgnore([
                'permission_id' => $permId, 'model_id' => $target->id, 'model_type' => User::class,
            ]);

            $grant = ['user_id' => $target->id, 'school_id' => $school->id];
            if (! $mysql->table('user_school_access')->where($grant)->exists()) {
                $mysql->table('user_school_access')->insert($grant + ['created_at' => now(), 'updated_at' => now()]);
            }
        });

        AuditLogger::log('user.school_access_granted', $target, [
            'school_id' => $school->id, 'school_name' => $school->name,
        ]);

        return response()->json([
            'message' => "Access to school '{$school->name}' granted to {$target->name}.",
            'has_multi_school' => true,
            'accessible_schools' => $this->grantedSchools($actor, $target),
        ]);
    }

    /** DELETE /user-school-access/{user}/{school} — revoke access to a school */
    public function revoke(int $user, School $school): JsonResponse
    {
        $actor = $this->centralActor();
        $target = $this->centralAccount($actor, $user);
        abort_unless($target, 422, __('messages.school_access_needs_central_account'));
        $this->authorizeSchool($actor, $school);

        $mysql = $this->central();

        DB::connection($mysql->getName())->transaction(function () use ($mysql, $target, $school) {
            $mysql->table('user_school_access')
                ->where('user_id', $target->id)
                ->where('school_id', $school->id)
                ->delete();

            if (! $mysql->table('user_school_access')->where('user_id', $target->id)->exists()) {
                $permId = $mysql->table('permissions')->where('name', 'multi_school')->where('guard_name', 'web')->value('id');

                if ($permId) {
                    $mysql->table('model_has_permissions')
                        ->where('model_id', $target->id)
                        ->where('model_type', User::class)
                        ->where('permission_id', $permId)
                        ->delete();
                }
            }
        });

        AuditLogger::log('user.school_access_revoked', $target, [
            'school_id' => $school->id, 'school_name' => $school->name,
        ]);

        return response()->json([
            'message' => "Access to school '{$school->name}' revoked from {$target->name}.",
            'has_multi_school' => $mysql->table('user_school_access')->where('user_id', $target->id)->exists(),
            'accessible_schools' => $this->grantedSchools($actor, $target),
        ]);
    }

    private function central(): Connection
    {
        return DB::connection(config('database.default_central', 'mysql'));
    }

    /** A school's own accounts have no authority over other schools. */
    private function centralActor(): User
    {
        $actor = auth()->user();

        abort_unless(
            $actor && $actor->getConnectionName() === $this->central()->getName(),
            403,
            __('messages.you_do_not_have_access_to_grant')
        );

        return $actor;
    }

    private function centralAccount(User $actor, int $userId): ?User
    {
        $query = User::on($this->central()->getName());

        $target = app(TenancyManager::class)->isInitialized()
            ? $query->where('email', User::findOrFail($userId)->email)->first()
            : $query->findOrFail($userId);

        abort_if(
            $target && $target->isSuperAdmin() && ! $actor->isSuperAdmin(),
            403,
            __('messages.you_do_not_have_access_to_grant')
        );

        return $target;
    }

    /** School ids the actor may hand out; null means every school. */
    private function manageableSchoolIds(User $actor): ?array
    {
        if ($actor->isSuperAdmin()) {
            return null;
        }

        return $this->central()->table('user_school_access')
            ->where('user_id', $actor->id)
            ->pluck('school_id')
            ->push($actor->school_id)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function authorizeSchool(User $actor, School $school): void
    {
        $allowed = $this->manageableSchoolIds($actor);

        abort_unless(
            $allowed === null || in_array((int) $school->id, $allowed, true),
            403,
            __('messages.you_do_not_have_access_to_grant')
        );
    }

    private function grantedSchools(User $actor, User $target): Collection
    {
        $allowed = $this->manageableSchoolIds($actor);

        return $this->central()->table('user_school_access')
            ->join('schools', 'user_school_access.school_id', '=', 'schools.id')
            ->where('user_school_access.user_id', $target->id)
            ->when($allowed !== null, fn ($q) => $q->whereIn('schools.id', $allowed))
            ->select('schools.id', 'schools.name', 'schools.level')
            ->get();
    }

    private function hasMultiSchool(User $target): bool
    {
        return $this->central()->table('model_has_permissions')
            ->join('permissions', 'model_has_permissions.permission_id', '=', 'permissions.id')
            ->where('model_has_permissions.model_id', $target->id)
            ->where('model_has_permissions.model_type', User::class)
            ->where('permissions.name', 'multi_school')
            ->where('permissions.guard_name', 'web')
            ->exists();
    }
}
