<?php

namespace Tests\Feature;

use App\Actions\ProvisionSchool;
use App\Models\School;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Access\PermissionEnforcement;
use App\Services\TenancyManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The "enforce permissions" switch: off by default (nothing changes), on makes the ticks binding for the
 * main modules, never touches the owner, and can only narrow access. Runs in a real school database.
 */
class PermissionEnforcementTest extends TestCase
{
    private ?School $school = null;

    protected function tearDown(): void
    {
        $tenancy = app(TenancyManager::class);
        if ($tenancy->isInitialized()) {
            $tenancy->end();
        }
        if ($this->school) {
            $school = $this->school->fresh();
            if ($school?->database) {
                try {
                    DB::connection('mysql')->statement("DROP DATABASE IF EXISTS `{$school->database}`");
                } catch (\Throwable) {
                }
            }
            Subscription::where('school_id', $school?->id)->delete();
            User::where('school_id', $school?->id)->forceDelete();
            $school?->forceDelete();
        }
        User::where('email', 'like', '%@enforce-test.local')->forceDelete();

        parent::tearDown();
    }

    public function test_routes_map_to_the_permission_they_need(): void
    {
        $need = fn (string $method, string $uri) => PermissionEnforcement::required(Request::create('/api/'.$uri, $method));

        $this->assertSame('students.view', $need('GET', 'students'));
        $this->assertSame('students.create', $need('POST', 'students/register'));
        $this->assertSame('students.edit', $need('PUT', 'students/5/full'));
        $this->assertSame('students.delete', $need('DELETE', 'students/5'));
        $this->assertSame('expenses.approve', $need('POST', 'expenses/5/approve'));
        $this->assertSame('payroll.mark_paid', $need('POST', 'payroll/5/mark-paid'));
        $this->assertSame('invoices.generate', $need('POST', 'invoices/generate'));
        $this->assertSame('reports.view', $need('GET', 'reports/collections'));
        $this->assertSame('reports.export', $need('GET', 'reports/collections/pdf'));
        $this->assertSame('sms.send', $need('POST', 'sms/blast'));
        $this->assertSame('attendance.mark', $need('POST', 'attendance/bulk-mark'));
        $this->assertSame('inventory.manage', $need('POST', 'inventory/items'));
        // governed by restrictions, not grants, or not governed at all: let through
        $this->assertNull($need('PUT', 'invoices/5'));
        $this->assertNull($need('PUT', 'payments/5'));
        $this->assertNull($need('GET', 'branding'));
        $this->assertSame('exams.view', $need('GET', 'exams'));
        $this->assertSame('exams.enter_marks', $need('PUT', 'exams/5/marks'));
        $this->assertSame('exams.publish', $need('POST', 'exams/5/publish'));
        $this->assertSame('exams.manage', $need('POST', 'subjects'));
        $this->assertSame('attendance.view', $need('GET', 'attendance/history'));
        $this->assertSame('attendance.view', $need('GET', 'attendance/history/pupils'));
        $this->assertSame('exams.comment', $need('POST', 'exams/5/comments/apply'));
        $this->assertSame('exams.comment', $need('POST', 'exams/5/comments/submit'));
        $this->assertSame('exams.manage', $need('POST', 'exams/5/comments/reopen'));
        $this->assertSame('exams.view', $need('GET', 'exam-comment-bands'));
        $this->assertSame('exams.manage', $need('PUT', 'exam-comment-bands'));
        $this->assertSame('exams.view', $need('GET', 'students/5/exam-history'));
        $this->assertNull($need('GET', 'branding'));
    }

    public function test_switch_is_off_by_default_and_then_makes_the_ticks_real(): void
    {
        config(['app.debug' => true]);
        foreach (['admin', 'accountant'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $slug = 'test-enf-'.substr(md5(uniqid()), 0, 5);
        $school = School::create(['name' => 'ENF', 'code' => 'EN'.rand(10, 99), 'slug' => $slug, 'level' => 'primary', 'email' => "admin.{$slug}@test.local"]);
        app(ProvisionSchool::class)->execute($school, trialDays: 30, trialPlan: 'enterprise');
        Subscription::where('school_id', $school->id)->update(['status' => 'active', 'plan' => 'enterprise', 'starts_at' => now()->subDays(40), 'expires_at' => now()->addYear()]);
        $this->school = $school;

        $owner = User::create(['name' => 'Owner', 'email' => 'owner.'.uniqid().'@enforce-test.local', 'password' => Hash::make('password'), 'school_id' => $school->id, 'is_active' => true]);
        $owner->syncRoles(['admin']);

        $tenancy = app(TenancyManager::class);
        $tenant = function (callable $fn) use ($tenancy, $school) {
            $tenancy->initialize($school->fresh());
            try {
                return $fn();
            } finally {
                $tenancy->end();
            }
        };
        $clerkId = $tenant(function () {
            $u = User::create(['name' => 'Clerk', 'email' => 'clerk.'.uniqid().'@enforce-test.local', 'password' => Hash::make('password'), 'is_active' => true]);
            $u->syncRoles(['accountant']);

            return $u->id;
        });
        $as = fn (User $u) => $this->actingAs($u)->withHeaders(['X-School-Slug' => $school->slug]);
        $clerk = fn () => $tenant(fn () => User::find($clerkId));
        $accRoleId = $tenant(fn () => Role::findByName('accountant', 'web')->id);
        $status = fn (string $method, string $uri, array $body = []) => $as($clerk())->json($method, '/api/'.$uri, $body)->getStatusCode();

        // ── OFF: ticks do nothing, even when everything is taken away from this person ──
        $roles = $as($owner)->getJson('/api/access/roles')->assertOk();
        $this->assertFalse($roles->json('enforce'));
        $this->assertTrue($roles->json('can_enforce'));
        $as($owner)->putJson("/api/access/users/{$clerkId}/permissions", ['permissions' => [], 'forbidden_permissions' => ['students.view', 'expenses.create']])->assertOk();
        $this->assertSame(200, $status('GET', 'students'), 'enforcement is off, the accountant keeps working');
        $this->assertNotSame(403, $status('POST', 'expenses'));

        // ── only an owner can flip the switch ──
        $this->assertSame(403, $status('PUT', 'access/enforcement', ['enforce' => true]));
        $as($owner)->putJson('/api/access/enforcement', [])->assertStatus(422);

        // ── ON: the same person is now held to the ticks ──
        $as($owner)->putJson('/api/access/enforcement', ['enforce' => true])->assertOk()->assertJsonPath('enforce', true);
        $this->assertTrue($as($owner)->getJson('/api/access/roles')->json('enforce'));
        $this->assertSame(403, $status('GET', 'students'), 'students.view is taken away from this person');
        $this->assertSame(403, $status('POST', 'expenses'), 'expenses.create is taken away from this person');
        $this->assertSame(200, $status('GET', 'expenses'), 'what was not taken away keeps working: the role was given its current access');
        $this->assertSame(200, $status('GET', 'invoices'));
        $this->assertSame(200, $status('GET', 'fee-structures'));

        // the owner is never restricted
        $this->assertSame(200, $as($owner)->getJson('/api/students')->getStatusCode());

        // take a tick off the ROLE instead, and give one back to the person
        $as($owner)->putJson("/api/access/users/{$clerkId}/permissions", ['permissions' => [], 'forbidden_permissions' => []])->assertOk();
        $this->assertSame(200, $status('GET', 'students'));
        $all = $as($owner)->getJson('/api/access/roles')->json('roles');
        $current = collect($all)->firstWhere('name', 'accountant')['permissions'];
        $as($owner)->putJson("/api/access/roles/{$accRoleId}/permissions", ['permissions' => array_values(array_diff($current, ['guardians.view']))])->assertOk();
        $this->assertSame(403, $status('GET', 'guardians'));
        $this->assertSame(200, $status('GET', 'students'));
        $as($owner)->putJson("/api/access/users/{$clerkId}/permissions", ['permissions' => ['guardians.view'], 'forbidden_permissions' => []])->assertOk();
        $this->assertSame(200, $status('GET', 'guardians'), 'a personal grant on top of the role');

        // switching on again later does not hand back what the owner removed
        $as($owner)->putJson('/api/access/enforcement', ['enforce' => false])->assertOk();
        $as($owner)->putJson('/api/access/enforcement', ['enforce' => true])->assertOk();
        $as($owner)->putJson("/api/access/users/{$clerkId}/permissions", ['permissions' => [], 'forbidden_permissions' => []])->assertOk();
        $this->assertSame(403, $status('GET', 'guardians'), 'removed from the role, stays removed');

        // ── the exam module: switching on gave teachers and heads what their roles do today ──
        $roles = $as($owner)->getJson('/api/access/roles')->assertOk();
        $this->assertArrayHasKey('Exams', $roles->json('all_permissions'), 'the access screen lists the exam permissions');
        $held = fn (string $role) => collect($roles->json('roles'))->firstWhere('name', $role)['permissions'] ?? [];
        $this->assertEqualsCanonicalizing(['exams.view', 'exams.enter_marks', 'exams.comment'], array_values(array_filter($held('teacher_pri'), fn ($p) => str_starts_with($p, 'exams.') && in_array($p, ['exams.view', 'exams.enter_marks', 'exams.comment', 'exams.manage', 'exams.publish'], true))));
        $this->assertContains('exams.publish', $held('head_teacher'));
        $this->assertNotContains('exams.publish', $held('teacher_pri'));

        $teacherId = $tenant(function () {
            $u = User::create(['name' => 'Teacher', 'email' => 'teacher.'.uniqid().'@enforce-test.local', 'password' => Hash::make('password'), 'is_active' => true]);
            $u->syncRoles(['teacher_pri']);

            return $u->id;
        });
        $teacher = fn () => $tenant(fn () => User::find($teacherId));
        $teacherStatus = fn (string $method, string $uri) => $as($teacher())->json($method, '/api/'.$uri)->getStatusCode();
        $this->assertSame(200, $teacherStatus('GET', 'exams'), 'a teacher can read exams');
        $as($owner)->putJson("/api/access/users/{$teacherId}/permissions", ['permissions' => [], 'forbidden_permissions' => ['exams.view']])->assertOk();
        $this->assertSame(403, $teacherStatus('GET', 'exams'), 'taking the tick away closes the module for this person');
        $this->assertSame(403, $teacherStatus('POST', 'exams/1/publish'), 'and publishing was never theirs');

        // ── OFF again: back to exactly the old behaviour ──
        $as($owner)->putJson('/api/access/enforcement', ['enforce' => false])->assertOk();
        $this->assertSame(200, $status('GET', 'guardians'));
        $this->assertSame(200, $teacherStatus('GET', 'exams'), 'with the switch off the tick means nothing again');
    }
}
