<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;

class UserSchoolAccessController extends Controller
{
    /** GET /user-school-access/{user} — list accessible schools for a user */
    public function show(User $user): JsonResponse
    {
        // user_school_access is a central-DB concept (multi-school grants live in the
        // central DB). Route model binding resolved $user from central DB before
        // InitializeTenancy switched to tenant — use explicit central queries throughout
        // so we never accidentally hit the tenant DB or trigger cross-DB JOIN issues.
        $mysql = \DB::connection('mysql');

        $schools = $mysql->table('user_school_access')
            ->join('schools', 'user_school_access.school_id', '=', 'schools.id')
            ->where('user_school_access.user_id', $user->getKey())
            ->select('schools.id', 'schools.name', 'schools.level')
            ->get();

        $hasMultiSchool = $mysql->table('model_has_permissions')
            ->join('permissions', 'model_has_permissions.permission_id', '=', 'permissions.id')
            ->where('model_has_permissions.model_id', $user->getKey())
            ->where('model_has_permissions.model_type', User::class)
            ->where('permissions.name', 'multi_school')
            ->where('permissions.guard_name', 'web')
            ->exists();

        return response()->json([
            'user_id' => $user->id,
            'primary_school_id' => $user->school_id,
            'has_multi_school' => $hasMultiSchool,
            'accessible_schools' => $schools,
        ]);
    }

    /** POST /user-school-access — grant access to a school */
    public function grant(Request $request): JsonResponse
    {
        // Validate against central DB (users and schools live there)
        $data = $request->validate([
            'user_id' => 'required|exists:mysql.users,id',
            'school_id' => 'required|exists:mysql.schools,id',
        ]);

        $mysql = \DB::connection('mysql');

        $user = User::on('mysql')->findOrFail($data['user_id']);
        $school = School::findOrFail($data['school_id']);

        // Owners may only grant access to schools they themselves can access
        $actor = auth()->user();
        $actorIsAdmin = $mysql->table('model_has_roles')
            ->join('roles', 'model_has_roles.role_id', '=', 'roles.id')
            ->where('model_has_roles.model_id', $actor->getKey())
            ->where('model_has_roles.model_type', User::class)
            ->where('roles.name', 'superadmin')
            ->exists();

        if (! $actorIsAdmin) {
            $canAccess = $mysql->table('user_school_access')
                ->where('user_id', $actor->getKey())
                ->where('school_id', $school->id)
                ->exists();
            if (! $canAccess) {
                return response()->json(['message' => __('messages.you_do_not_have_access_to_grant')], 403);
            }
        }

        // Remove multi_school from forbidden_permissions if present
        $forbidden = $user->forbidden_permissions ?? [];
        if (in_array('multi_school', $forbidden, true)) {
            $mysql->table('users')
                ->where('id', $user->id)
                ->update(['forbidden_permissions' => json_encode(array_values(array_diff($forbidden, ['multi_school'])))]);
        }

        // Ensure multi_school permission exists in central DB and is granted to user
        $perm = $mysql->table('permissions')
            ->where('name', 'multi_school')
            ->where('guard_name', 'web')
            ->first();

        if (! $perm) {
            $permId = $mysql->table('permissions')->insertGetId([
                'name' => 'multi_school',
                'guard_name' => 'web',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            $permId = $perm->id;
        }

        $alreadyHas = $mysql->table('model_has_permissions')
            ->where('model_id', $user->id)
            ->where('model_type', User::class)
            ->where('permission_id', $permId)
            ->exists();

        if (! $alreadyHas) {
            $mysql->table('model_has_permissions')->insert([
                'permission_id' => $permId,
                'model_id' => $user->id,
                'model_type' => User::class,
            ]);
        }

        // Upsert school access in central DB
        $alreadyAccess = $mysql->table('user_school_access')
            ->where('user_id', $user->id)
            ->where('school_id', $school->id)
            ->exists();

        if (! $alreadyAccess) {
            $mysql->table('user_school_access')->insert([
                'user_id' => $user->id,
                'school_id' => $school->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        AuditLogger::log('user.school_access_granted', $user, [
            'school_id' => $school->id, 'school_name' => $school->name,
        ]);

        $schools = $mysql->table('user_school_access')
            ->join('schools', 'user_school_access.school_id', '=', 'schools.id')
            ->where('user_school_access.user_id', $user->id)
            ->select('schools.id', 'schools.name', 'schools.level')
            ->get();

        return response()->json([
            'message' => "Access to school '{$school->name}' granted to {$user->name}.",
            'has_multi_school' => true,
            'accessible_schools' => $schools,
        ]);
    }

    /** DELETE /user-school-access/{user}/{school} — revoke access to a school */
    public function revoke(User $user, School $school): JsonResponse
    {
        $mysql = \DB::connection('mysql');

        $mysql->table('user_school_access')
            ->where('user_id', $user->getKey())
            ->where('school_id', $school->id)
            ->delete();

        $remaining = $mysql->table('user_school_access')
            ->where('user_id', $user->getKey())
            ->count();

        if ($remaining === 0) {
            $permId = $mysql->table('permissions')
                ->where('name', 'multi_school')
                ->where('guard_name', 'web')
                ->value('id');

            if ($permId) {
                $mysql->table('model_has_permissions')
                    ->where('model_id', $user->getKey())
                    ->where('model_type', User::class)
                    ->where('permission_id', $permId)
                    ->delete();
            }
        }

        AuditLogger::log('user.school_access_revoked', $user, [
            'school_id' => $school->id, 'school_name' => $school->name,
        ]);

        $schools = $mysql->table('user_school_access')
            ->join('schools', 'user_school_access.school_id', '=', 'schools.id')
            ->where('user_school_access.user_id', $user->getKey())
            ->select('schools.id', 'schools.name', 'schools.level')
            ->get();

        return response()->json([
            'message' => "Access to school '{$school->name}' revoked from {$user->name}.",
            'has_multi_school' => $remaining > 0,
            'accessible_schools' => $schools,
        ]);
    }
}
