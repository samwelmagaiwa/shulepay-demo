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
 * Saving school branding from inside a school: the accounts there have no school_id of
 * their own, and the request's school_id is stripped by InitializeTenancy.
 */
class BrandingTenantTest extends TestCase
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

    private function call_as(string $token, string $method, string $url, array $data = [])
    {
        app(TenancyManager::class)->end();
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'X-School-Id' => (string) $this->school->id])
            ->json($method, $url, $data);
    }

    public function test_a_school_admin_saves_their_own_schools_details(): void
    {
        [, $token] = $this->tenantUser('admin');

        // Re-sending the school's own code must not count as "already used".
        $this->call_as($token, 'POST', '/api/branding', ['app_name' => 'Kwanza', 'code' => $this->school->code, 'motto' => 'Elimu'])
            ->assertOk();

        $school = $this->school->fresh();
        $this->assertSame('Kwanza', $school->settings['branding']['app_name']);
        $this->assertSame('Elimu', $school->settings['letterhead']['motto']);

        $this->call_as($token, 'POST', '/api/branding', ['code' => $this->other->code])->assertStatus(422);
        $this->call_as($token, 'DELETE', '/api/branding/logo')->assertOk();
    }

    public function test_a_school_admin_cannot_name_another_school(): void
    {
        [, $token] = $this->tenantUser('admin');

        $this->call_as($token, 'POST', '/api/branding', ['school_id' => $this->other->id, 'app_name' => 'Mine'])
            ->assertOk();
        $this->call_as($token, 'POST', '/api/superadmin/branding', ['school_id' => $this->other->id, 'app_name' => 'Hacked'])
            ->assertUnauthorized();

        $this->assertArrayNotHasKey('branding', $this->other->fresh()->settings ?? []);
        $this->assertSame('Mine', $this->school->fresh()->settings['branding']['app_name']);
    }

    public function test_the_superadmin_edits_the_picked_school_while_another_is_selected(): void
    {
        $super = $this->centralUser('superadmin', null);
        $token = $super->createToken('t')->plainTextToken;

        // X-School-Id names school A (the header switcher); the page picked school B.
        $this->call_as($token, 'POST', '/api/superadmin/branding', ['school_id' => $this->other->id, 'app_name' => 'Picked'])
            ->assertOk()->assertJsonPath('school_id', $this->other->id);
        $this->assertSame('Picked', $this->other->fresh()->settings['branding']['app_name']);

        $this->call_as($token, 'GET', "/api/superadmin/branding?school_id={$this->other->id}")
            ->assertOk()->assertJsonPath('app_name', 'Picked');
        // No school_id is "System Default": there is no school record behind it.
        $this->call_as($token, 'GET', '/api/superadmin/branding')->assertOk()->assertJsonPath('code', null);
    }
}
