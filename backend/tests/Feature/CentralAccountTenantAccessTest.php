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
 * The X-School-Id header is chosen by the client. A central account that is not the
 * superadmin may only open the schools it is assigned or granted.
 */
class CentralAccountTenantAccessTest extends TestCase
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

    private function call_as(string $token, string $method, string $url, array $data = [])
    {
        app(TenancyManager::class)->end();
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-School-Id' => (string) $this->school->id])
            ->json($method, $url, $data);
    }

    public function test_a_central_owner_of_another_school_is_refused(): void
    {
        $owner = $this->centralUser('admin', $this->other->id);
        $token = $owner->createToken('t')->plainTextToken;

        $this->call_as($token, 'GET', '/api/users')->assertForbidden();
    }

    public function test_a_central_parent_never_enters_a_school_database(): void
    {
        Role::firstOrCreate(['name' => 'parent', 'guard_name' => 'web']);
        $parent = $this->centralUser('parent', $this->school->id);

        $this->call_as($parent->createToken('t')->plainTextToken, 'GET', '/api/auth/me')->assertForbidden();
    }

    public function test_a_central_owner_reaches_their_own_and_granted_schools(): void
    {
        $own = $this->centralUser('admin', $this->school->id);
        $this->call_as($own->createToken('t')->plainTextToken, 'GET', '/api/users')->assertOk();

        app(TenancyManager::class)->end();
        $granted = $this->centralUser('admin', $this->other->id);
        $this->grantRow($granted->id, $this->school->id);
        $this->call_as($granted->createToken('t')->plainTextToken, 'GET', '/api/users')->assertOk();
    }
}
