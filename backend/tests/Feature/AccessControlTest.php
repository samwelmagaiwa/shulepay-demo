<?php

namespace Tests\Feature;

use App\Actions\ProvisionSchool;
use App\Http\Controllers\Admin\AccessController;
use App\Models\InventoryItem;
use App\Models\School;
use App\Models\Subscription;
use App\Models\User;
use App\Services\TenancyManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A school owner controls access for THEIR OWN staff (what each role may do, and per-person grants
 * and restrictions); the platform superadmin controls everyone, owners included; nobody else can.
 * Runs in two real school databases and drops them afterwards.
 */
class AccessControlTest extends TestCase
{
    /** @var array<int, School> */
    private array $schools = [];

    protected function tearDown(): void
    {
        $tenancy = app(TenancyManager::class);
        if ($tenancy->isInitialized()) {
            $tenancy->end();
        }

        foreach ($this->schools as $school) {
            $school = $school->fresh();
            if ($school?->database) {
                try {
                    DB::connection('mysql')->statement("DROP DATABASE IF EXISTS `{$school->database}`");
                } catch (\Throwable) {
                    // best-effort
                }
            }
            Subscription::where('school_id', $school?->id)->delete();
            User::where('school_id', $school?->id)->forceDelete();
            $school?->forceDelete();
        }
        User::where('email', 'like', '%@access-test.local')->forceDelete();

        parent::tearDown();
    }

    private function school(string $tag): School
    {
        $slug = 'test-acc-'.$tag.'-'.substr(md5(uniqid()), 0, 5);
        $school = School::create(['name' => "ACC {$tag}", 'code' => 'AX'.rand(10, 99).strtoupper($tag), 'slug' => $slug, 'level' => 'primary', 'email' => "admin.{$slug}@test.local"]);
        app(ProvisionSchool::class)->execute($school, trialDays: 30, trialPlan: 'enterprise');
        Subscription::where('school_id', $school->id)->update(['status' => 'active', 'plan' => 'enterprise', 'starts_at' => now()->subDays(40), 'expires_at' => now()->addYear()]);

        return $this->schools[] = $school;
    }

    private function central(string $role, ?School $school): User
    {
        $u = User::create(['name' => ucfirst($role), 'email' => $role.'.'.uniqid().'@access-test.local', 'password' => Hash::make('password'), 'school_id' => $school?->id, 'is_active' => true]);
        $u->syncRoles([$role]);

        return $u;
    }

    public function test_owner_controls_their_staff_and_superadmin_controls_everyone(): void
    {
        config(['app.debug' => true]);
        foreach (['superadmin', 'admin', 'accountant', 'teacher_pri', 'head_teacher', 'parent'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $a = $this->school('a');
        $b = $this->school('b');
        $super = $this->central('superadmin', null);
        $ownerA = $this->central('admin', $a);
        $accountant = $this->central('accountant', $a);
        $teacher = $this->central('teacher_pri', $a);

        $tenancy = app(TenancyManager::class);
        $tenant = function (School $school, callable $fn) use ($tenancy) {
            $tenancy->initialize($school->fresh());
            try {
                return $fn();
            } finally {
                $tenancy->end();
            }
        };
        $as = fn (User $u, School $s) => $this->actingAs($u)->withHeaders(['X-School-Slug' => $s->slug]);

        // a head teacher and a second owner inside school A's own database
        [$staffId, $otherOwnerId] = $tenant($a, function () {
            $mk = function (string $role) {
                $u = User::create(['name' => ucfirst($role), 'email' => $role.'.'.uniqid().'@access-test.local', 'password' => Hash::make('password'), 'is_active' => true]);
                $u->syncRoles([$role]);

                return $u->id;
            };

            return [$mk('head_teacher'), $mk('admin')];
        });

        // ── what a school owner sees: staff roles and the permissions a school may grant ──
        $roles = $as($ownerA, $a)->getJson('/api/access/roles')->assertOk()->json();
        $names = collect($roles['roles'])->pluck('name')->all();
        $this->assertContains('accountant', $names);
        $this->assertNotContains('admin', $names, 'the owner role is not editable by the school');
        $this->assertNotContains('superadmin', $names);
        $this->assertTrue($roles['can_edit_roles']);
        $this->assertArrayNotHasKey('Schools', $roles['all_permissions'], 'school management stays with the platform');
        $this->assertArrayNotHasKey('Access', $roles['all_permissions'], 'cross-school access stays with the platform');
        $this->assertArrayHasKey('Suppliers', $roles['all_permissions']);

        // ── ...edits what a role may do, in their own school ───────────────────
        $accRole = collect($roles['roles'])->firstWhere('name', 'accountant');
        $rolePerms = fn (School $s) => $tenant($s, fn () => Role::findByName('accountant', 'web')->permissions->pluck('name')->all());
        $legacy = array_values(array_diff($rolePerms($a), array_merge(...array_values(AccessController::delegatable()))));
        $this->assertNotEmpty($legacy, 'a school database carries older permission names the screen cannot show');

        // the screen sends back everything the role holds, plus the change; the old names must survive untouched
        $sent = array_values(array_unique([...$rolePerms($a), 'suppliers.view', 'suppliers.create']));
        $as($ownerA, $a)->putJson("/api/access/roles/{$accRole['id']}/permissions", ['permissions' => $sent])->assertOk();
        $this->assertContains('suppliers.view', $rolePerms($a));
        $this->assertContains('suppliers.create', $rolePerms($a));
        foreach ($legacy as $old) {
            $this->assertContains($old, $rolePerms($a), "older permission {$old} must not be lost");
        }
        // submitting only the visible ones does not strip them either
        $as($ownerA, $a)->putJson("/api/access/roles/{$accRole['id']}/permissions", ['permissions' => ['suppliers.view', 'suppliers.create']])->assertOk();
        foreach ($legacy as $old) {
            $this->assertContains($old, $rolePerms($a), "older permission {$old} must not be lost");
        }
        $this->assertNotContains('suppliers.create', $rolePerms($b), "school B's accountant is untouched");

        // ...but never what belongs to the platform, or the owner role itself
        $as($ownerA, $a)->putJson("/api/access/roles/{$accRole['id']}/permissions", ['permissions' => ['schools.create']])->assertStatus(422);
        $as($ownerA, $a)->putJson("/api/access/roles/{$accRole['id']}/permissions", ['permissions' => ['multi_school']])->assertStatus(422);
        $ownerRoleId = $tenant($a, fn () => Role::findByName('admin', 'web')->id);
        $as($ownerA, $a)->putJson("/api/access/roles/{$ownerRoleId}/permissions", ['permissions' => []])->assertForbidden();

        // ── staff: list, then grant on top of the role and take things away from one person ──
        $list = $as($ownerA, $a)->getJson('/api/access/users?role=head_teacher')->assertOk()->json('data');
        $this->assertContains($staffId, collect($list)->pluck('id')->all());

        $as($ownerA, $a)->putJson("/api/access/users/{$staffId}/permissions", [
            'permissions' => ['expenses.view'], 'forbidden_permissions' => ['payments.create'],
        ])->assertOk()->assertJsonPath('forbidden_permissions', ['payments.create']);
        $this->assertSame(['expenses.view'], $tenant($a, fn () => User::find($staffId)->getDirectPermissions()->pluck('name')->all()));
        $this->assertSame(['payments.create'], $tenant($a, fn () => User::find($staffId)->forbidden_permissions));

        $as($ownerA, $a)->putJson("/api/access/users/{$staffId}/permissions", ['permissions' => ['expenses.view'], 'forbidden_permissions' => ['expenses.view']])->assertStatus(422); // both at once
        $as($ownerA, $a)->putJson("/api/access/users/{$staffId}/permissions", ['permissions' => ['schools.view']])->assertStatus(422);
        $as($ownerA, $a)->putJson("/api/access/users/{$staffId}/permissions", ['permissions' => ['multi_school']])->assertStatus(422);

        // an owner cannot touch another owner; the superadmin can
        $as($ownerA, $a)->putJson("/api/access/users/{$otherOwnerId}/permissions", ['permissions' => ['reports.view']])->assertForbidden();
        $as($super, $a)->putJson("/api/access/users/{$otherOwnerId}/permissions", ['permissions' => ['reports.view']])->assertOk();

        // ── clearing everything must work (an empty list is a valid answer) ─────
        $as($ownerA, $a)->putJson("/api/access/users/{$staffId}/permissions", ['permissions' => [], 'forbidden_permissions' => []])->assertOk();
        $this->assertSame([], $tenant($a, fn () => User::find($staffId)->getDirectPermissions()->pluck('name')->all()));
        $as($ownerA, $a)->putJson("/api/access/roles/{$accRole['id']}/permissions", ['permissions' => []])->assertOk();
        foreach ($legacy as $old) {
            $this->assertContains($old, $rolePerms($a), 'clearing the visible permissions still leaves the older names');
        }
        $as($ownerA, $a)->putJson("/api/access/roles/{$accRole['id']}/permissions", ['permissions' => ['suppliers.view', 'suppliers.create']])->assertOk();

        // ── the owner (central) and staff (school database) can share an id; that is not "yourself" ──
        $twinId = $tenant($a, function () use ($ownerA) {
            $u = new User(['name' => 'Same Id', 'email' => 'twin.'.uniqid().'@access-test.local', 'password' => Hash::make('password'), 'is_active' => true]);
            $u->id = $ownerA->id;
            $u->save();
            $u->syncRoles(['head_teacher']);

            return $u->id;
        });
        $as($ownerA, $a)->putJson("/api/access/users/{$twinId}/permissions", ['permissions' => ['reports.view']])->assertOk();

        // ── a permission that the application really enforces: stock adjustments ──
        [$itemId, $clerkId] = $tenant($a, function () {
            $item = InventoryItem::create(['type' => 'consumable', 'name' => 'Chalk', 'quantity' => 10, 'reorder_level' => 1, 'is_active' => true]);
            $clerk = User::create(['name' => 'Clerk', 'email' => 'clerk.'.uniqid().'@access-test.local', 'password' => Hash::make('password'), 'is_active' => true]);
            $clerk->syncRoles(['accountant']);

            return [$item->id, $clerk->id];
        });
        $clerk = fn () => $tenant($a, fn () => User::find($clerkId));
        $adjust = fn () => $this->actingAs($clerk())->withHeaders(['X-School-Slug' => $a->slug])
            ->postJson("/api/inventory/items/{$itemId}/transaction", ['type' => 'adjustment', 'quantity' => 5, 'transaction_date' => now()->toDateString()])->getStatusCode();
        $as($ownerA, $a)->putJson("/api/access/users/{$clerkId}/permissions", ['permissions' => [], 'forbidden_permissions' => ['inventory.adjustment']])->assertOk();
        $this->assertSame(403, $adjust(), 'without inventory.adjustment the accountant cannot adjust stock');
        $as($ownerA, $a)->putJson("/api/access/users/{$clerkId}/permissions", ['permissions' => ['inventory.adjustment'], 'forbidden_permissions' => []])->assertOk();
        $this->assertSame(201, $adjust(), 'granted by the owner, the same accountant can');

        // ── the superadmin controls the school the same way, from outside ─────
        $as($super, $a)->getJson('/api/access/roles')->assertOk()->assertJsonPath('can_edit_roles', true);
        $as($super, $a)->putJson("/api/access/roles/{$accRole['id']}/permissions", ['permissions' => ['suppliers.view']])->assertOk();
        $this->assertContains('suppliers.view', $rolePerms($a));
        $this->assertNotContains('suppliers.create', $rolePerms($a));
        $as($super, $a)->getJson('/api/access/users')->assertOk();

        // ── nobody else gets in ───────────────────────────────────────────────
        foreach ([$accountant, $teacher] as $outsider) {
            $as($outsider, $a)->getJson('/api/access/roles')->assertForbidden();
            $as($outsider, $a)->getJson('/api/access/users')->assertForbidden();
            $as($outsider, $a)->putJson("/api/access/roles/{$accRole['id']}/permissions", ['permissions' => ['suppliers.create']])->assertForbidden();
            $as($outsider, $a)->putJson("/api/access/users/{$staffId}/permissions", ['permissions' => ['reports.view']])->assertForbidden();
        }
        $this->assertNotContains('suppliers.create', $rolePerms($a), 'refused attempts changed nothing');

        // ── the platform-wide pages stay the superadmin's ─────────────────────
        $as($ownerA, $a)->getJson('/api/superadmin/roles')->assertForbidden();
        $as($ownerA, $a)->getJson('/api/superadmin/users')->assertForbidden();
    }
}
