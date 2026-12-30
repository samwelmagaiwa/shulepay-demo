<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * In the shared database every school uses the same roles, so an owner may only adjust individual
 * staff of their own school; changing what a role can do stays with the platform superadmin.
 */
class AccessControlCentralTest extends TestCase
{
    use RefreshDatabase;

    private function as(User $user)
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('active_school');

        return $this->withToken($user->createToken('t')->plainTextToken);
    }

    public function test_in_the_shared_database_an_owner_manages_only_their_own_staff(): void
    {
        foreach (['superadmin', 'admin', 'accountant', 'head_teacher'] as $r) {
            Role::firstOrCreate(['name' => $r, 'guard_name' => 'web']);
        }
        $a = School::create(['name' => 'Msingi', 'code' => 'MSG', 'slug' => 'msingi', 'level' => 'primary']);
        $b = School::create(['name' => 'Baraka', 'code' => 'BRK', 'slug' => 'baraka', 'level' => 'primary']);
        $mk = function (string $role, ?School $s) {
            $u = User::factory()->create(['school_id' => $s?->id]);
            $u->assignRole($role);

            return $u;
        };
        $ownerA = $mk('admin', $a);
        $staffA = $mk('head_teacher', $a);
        $staffB = $mk('head_teacher', $b);
        $super = $mk('superadmin', null);

        $roles = $this->as($ownerA)->getJson('/api/access/roles')->assertOk()->json();
        $this->assertFalse($roles['can_edit_roles'], 'roles are shared by every school here');
        $accountantId = collect($roles['roles'])->firstWhere('name', 'accountant')['id'];
        $this->as($ownerA)->putJson("/api/access/roles/{$accountantId}/permissions", ['permissions' => ['reports.view']])->assertForbidden();

        $ids = collect($this->as($ownerA)->getJson('/api/access/users')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($staffA->id, $ids);
        $this->assertNotContains($staffB->id, $ids, "another school's staff are not listed");
        $this->assertNotContains($super->id, $ids, 'the superadmin is never listed');

        $this->as($ownerA)->putJson("/api/access/users/{$staffA->id}/permissions", ['permissions' => ['reports.view']])->assertOk();
        $this->assertTrue($staffA->fresh()->hasDirectPermission('reports.view'));
        $this->as($ownerA)->putJson("/api/access/users/{$staffB->id}/permissions", ['permissions' => ['reports.view']])->assertNotFound();

        // the superadmin may still change a shared role
        $this->as($super)->putJson("/api/access/roles/{$accountantId}/permissions", ['permissions' => ['reports.view']])->assertOk();
    }
}
