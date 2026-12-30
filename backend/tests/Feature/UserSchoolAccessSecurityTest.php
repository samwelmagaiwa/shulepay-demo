<?php

namespace Tests\Feature;

use App\Actions\ProvisionSchool;
use App\Models\School;
use App\Models\Subscription;
use App\Models\User;
use App\Services\TenancyManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Multi-school grants live in the central database, but the staff page of a school lists
 * that school's own (tenant) users. The same numeric id is a different person in each, so
 * an id from one must never be used to look someone up in the other.
 *
 * Like the other tenant tests it uses no RefreshDatabase and cleans up after itself.
 */
class UserSchoolAccessSecurityTest extends TestCase
{
    private ?School $school = null;

    private ?School $other = null;

    /** @var list<User> */
    private array $central = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['superadmin', 'admin', 'accountant'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $slug = 'test-usa-'.substr(md5(uniqid()), 0, 6);
        $this->school = School::create([
            'name' => 'Access School A', 'code' => 'USA'.random_int(100, 999), 'slug' => $slug,
            'level' => 'primary', 'email' => "admin.{$slug}@test.local",
        ]);
        app(ProvisionSchool::class)->execute($this->school, trialDays: 30, trialPlan: 'enterprise');
        $this->other = School::create([
            'name' => 'Access School B', 'code' => 'USB'.random_int(100, 999), 'slug' => $slug.'-b',
            'level' => 'primary', 'email' => "b.{$slug}@test.local",
        ]);
    }

    protected function tearDown(): void
    {
        $tenancy = app(TenancyManager::class);
        if ($tenancy->isInitialized()) {
            $tenancy->end();
        }

        foreach ($this->central as $user) {
            DB::connection('mysql')->table('user_school_access')->where('user_id', $user->id)->delete();
            $user->syncPermissions([]);
            $user->syncRoles([]);
            $user->tokens()->delete();
            $user->delete();
        }

        if ($database = $this->school?->fresh()?->database) {
            DB::connection('mysql')->statement("DROP DATABASE IF EXISTS `{$database}`");
        }
        if ($this->school) {
            Subscription::where('school_id', $this->school->id)->delete();
            User::where('school_id', $this->school->id)->delete();
            $this->school->fresh()?->forceDelete();
        }
        $this->other?->forceDelete();

        parent::tearDown();
    }

    private function centralUser(string $role, ?int $schoolId, ?string $email = null): User
    {
        $user = User::create([
            'name' => ucfirst($role), 'email' => $email ?? uniqid($role).'@test.local',
            'password' => Hash::make('password'), 'school_id' => $schoolId, 'is_active' => true,
        ]);
        $user->syncRoles([$role]);
        $this->central[] = $user;

        return $user;
    }

    /** A staff account of school A, with its token. $id forces the collision with a central id. */
    private function tenantUser(string $role, ?int $id = null, ?string $email = null): array
    {
        $tenancy = app(TenancyManager::class);
        $tenancy->initialize($this->school->fresh());

        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        if ($id !== null) {
            User::where('id', $id)->delete();
        }
        $user = new User;
        $user->forceFill(array_filter([
            'id' => $id, 'name' => 'Tenant '.$role, 'email' => $email ?? uniqid($role).'@tenant.local',
            'password' => Hash::make('password'), 'is_active' => true,
        ], fn ($v) => $v !== null))->save();
        $user->syncRoles([$role]);
        $token = $user->createToken('t')->plainTextToken;
        $tenancy->end();

        return [$user->id, $token];
    }

    private function grantRow(int $userId, int $schoolId): void
    {
        DB::connection('mysql')->table('user_school_access')->insert([
            'user_id' => $userId, 'school_id' => $schoolId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function grants(int $userId): array
    {
        return DB::connection('mysql')->table('user_school_access')
            ->where('user_id', $userId)->pluck('school_id')->map(fn ($id) => (int) $id)->all();
    }

    private function call_as(string $token, string $method, string $url, array $data = [])
    {
        app(TenancyManager::class)->end();
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-School-Id' => (string) $this->school->id])
            ->json($method, $url, $data);
    }

    public function test_a_school_admin_cannot_touch_central_accounts_by_id(): void
    {
        $victim = $this->centralUser('admin', $this->other->id);
        $this->grantRow($victim->id, $this->other->id);
        // The school's own admin happens to have the same numeric id as the victim.
        [, $token] = $this->tenantUser('admin', $victim->id);

        $this->call_as($token, 'GET', "/api/user-school-access/{$victim->id}")->assertForbidden();
        $this->call_as($token, 'DELETE', "/api/user-school-access/{$victim->id}/{$this->other->id}")->assertForbidden();
        $this->call_as($token, 'POST', '/api/user-school-access', ['user_id' => $victim->id, 'grant_school_id' => $this->school->id])
            ->assertForbidden();

        $this->assertSame([$this->other->id], $this->grants($victim->id));
    }

    public function test_the_superadmin_inside_a_school_reaches_the_account_with_the_same_email(): void
    {
        $super = $this->centralUser('superadmin', null);
        $token = $super->createToken('t')->plainTextToken;

        $namesake = $this->centralUser('admin', $this->school->id);   // shares only the id with the staff member
        $person = $this->centralUser('accountant', $this->school->id);
        [$tenantId] = $this->tenantUser('accountant', $namesake->id, $person->email);

        $this->call_as($token, 'GET', "/api/user-school-access/{$tenantId}")
            ->assertOk()
            ->assertJsonPath('central_account', true)
            ->assertJsonPath('user_id', $person->id);

        $this->call_as($token, 'POST', '/api/user-school-access', ['user_id' => $tenantId, 'grant_school_id' => $this->other->id])
            ->assertOk();
        $this->assertSame([$this->other->id], $this->grants($person->id));
        $this->assertSame([], $this->grants($namesake->id));

        $this->call_as($token, 'DELETE', "/api/user-school-access/{$tenantId}/{$this->other->id}")->assertOk();
        $this->assertSame([], $this->grants($person->id));

        [$schoolOnly] = $this->tenantUser('accountant');
        $this->call_as($token, 'GET', "/api/user-school-access/{$schoolOnly}")
            ->assertOk()->assertJsonPath('central_account', false);
        $this->call_as($token, 'POST', '/api/user-school-access', ['user_id' => $schoolOnly, 'grant_school_id' => $this->other->id])
            ->assertStatus(422);
    }

    public function test_the_platform_screen_works_on_central_accounts_even_with_a_school_selected(): void
    {
        $super = $this->centralUser('superadmin', null);
        $token = $super->createToken('t')->plainTextToken;
        $person = $this->centralUser('accountant', $this->school->id);

        $this->call_as($token, 'POST', '/api/superadmin/user-school-access', ['user_id' => $person->id, 'grant_school_id' => $this->other->id])
            ->assertOk();
        $this->call_as($token, 'GET', "/api/superadmin/user-school-access/{$person->id}")
            ->assertOk()->assertJsonPath('user_id', $person->id)->assertJsonCount(1, 'accessible_schools');
        $this->call_as($token, 'DELETE', "/api/superadmin/user-school-access/{$person->id}/{$this->other->id}")->assertOk();

        $this->assertSame([], $this->grants($person->id));

        $owner = $this->centralUser('admin', $this->school->id);
        $this->call_as($owner->createToken('t')->plainTextToken, 'GET', "/api/superadmin/user-school-access/{$person->id}")
            ->assertForbidden();
    }

    public function test_an_owner_manages_only_schools_they_can_access_themselves(): void
    {
        $owner = $this->centralUser('admin', $this->school->id);
        $token = $owner->createToken('t')->plainTextToken;
        $person = $this->centralUser('accountant', $this->school->id);
        $this->grantRow($person->id, $this->other->id);
        $super = $this->centralUser('superadmin', null);
        [$personHere] = $this->tenantUser('accountant', null, $person->email);
        [$superHere] = $this->tenantUser('accountant', null, $super->email);

        $this->call_as($token, 'GET', "/api/user-school-access/{$personHere}")
            ->assertOk()->assertJsonCount(0, 'accessible_schools');
        $this->call_as($token, 'DELETE', "/api/user-school-access/{$personHere}/{$this->other->id}")->assertForbidden();
        $this->call_as($token, 'POST', '/api/user-school-access', ['user_id' => $personHere, 'grant_school_id' => $this->other->id])
            ->assertForbidden();
        $this->call_as($token, 'GET', "/api/user-school-access/{$superHere}")->assertForbidden();

        $this->assertSame([$this->other->id], $this->grants($person->id));
    }
}
