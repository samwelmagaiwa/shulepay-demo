<?php

namespace Tests\Feature;

use App\Actions\ProvisionSchool;
use App\Models\AcademicYear;
use App\Models\Employee;
use App\Models\Enrollment;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\Term;
use App\Models\User;
use App\Services\TenancyManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Integration tests for tenant provisioning across all subscription plans.
 *
 * For each plan (basic, pro, enterprise) the suite:
 *   1. Provisions a real isolated tenant database
 *   2. Seeds data directly via models (no HTTP overhead for setup)
 *   3. Asserts all GET endpoints return 200 and contain the seeded data
 *   4. Asserts plan-gated endpoints return the right status (200 or 403)
 *   5. Tears down: drops the tenant database and removes central DB rows
 *
 * Run with:
 *   php artisan test --filter TenantProvisioningTest
 */
class TenantProvisioningTest extends TestCase
{
    // No RefreshDatabase — working against real MySQL; each test self-cleans.

    private array $provisioned = [];

    protected function tearDown(): void
    {
        foreach ($this->provisioned as $info) {
            $this->cleanUp($info);
        }
        $this->provisioned = [];

        app(TenancyManager::class)->end();

        parent::tearDown();
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Plan suites
    // ─────────────────────────────────────────────────────────────────────────

    public function test_basic_plan_provision_and_core_endpoints(): void
    {
        $info = $this->provision('basic');
        $this->assertProvisioned($info);
        $this->seedCoreData($info);
        $this->assertCoreEndpoints($info);
        $this->assertPlanGates($info, plan: 'basic');
    }

    public function test_pro_plan_provision_and_pro_endpoints(): void
    {
        $info = $this->provision('pro');
        $this->assertProvisioned($info);
        $this->seedCoreData($info);
        $this->seedProData($info);
        $this->assertCoreEndpoints($info);
        $this->assertProEndpoints($info);
        $this->assertPlanGates($info, plan: 'pro');
    }

    public function test_enterprise_plan_provision_and_enterprise_endpoints(): void
    {
        $info = $this->provision('enterprise');
        $this->assertProvisioned($info);
        $this->seedCoreData($info);
        $this->seedProData($info);
        $this->assertCoreEndpoints($info);
        $this->assertProEndpoints($info);
        $this->assertEnterpriseEndpoints($info);
        $this->assertPlanGates($info, plan: 'enterprise');
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Provision
    // ─────────────────────────────────────────────────────────────────────────

    private function provision(string $plan): array
    {
        $slug = "test-{$plan}-".substr(md5(uniqid()), 0, 6);

        $this->ensureRoles();

        $school = School::create([
            'name' => "Test {$plan} School",
            'code' => strtoupper(substr($plan, 0, 3)).rand(100, 999),
            'slug' => $slug,
            'level' => 'primary',
            'email' => "admin.{$slug}@test.local",
        ]);

        app(ProvisionSchool::class)->execute($school, trialDays: 30, trialPlan: $plan);

        // Upgrade to active paid plan so plan-gate tests work correctly
        Subscription::where('school_id', $school->id)->update([
            'status' => 'active',
            'plan' => $plan,
            'starts_at' => now()->subDays(40), // outside intro-offer window
            'expires_at' => now()->addYear(),
        ]);

        // Create an accountant user in the central DB for HTTP requests
        $accountant = User::create([
            'name' => "Accountant {$plan}",
            'email' => "accountant.{$slug}@test.local",
            'password' => Hash::make('password'),
            'school_id' => $school->id,
            'is_active' => true,
        ]);
        $accountant->syncRoles(['accountant']);

        $info = compact('plan', 'slug', 'school', 'accountant');
        $this->provisioned[] = $info;

        return $info;
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Assertion: provisioning succeeded
    // ─────────────────────────────────────────────────────────────────────────

    private function assertProvisioned(array $info): void
    {
        $school = $info['school']->fresh();

        $this->assertTrue($school->is_provisioned, 'School should be marked provisioned');
        $this->assertNotNull($school->database, 'School should have a tenant database name');

        $tenantDb = $school->database;
        $tables = DB::connection('mysql')
            ->select('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', [$tenantDb]);
        $tableNames = array_column($tables, 'TABLE_NAME');

        foreach (['academic_years', 'terms', 'students', 'enrollments', 'invoices', 'payments'] as $table) {
            $this->assertContains($table, $tableNames, "Tenant DB missing table: {$table}");
        }

        // terms.number drives the invoices-page TERM badges, arrears carry-over, and
        // the term filter — a tenant whose schema history ever left it NULLable again
        // would silently break all three, exactly as it did for schools provisioned
        // before this column existed on day one.
        $numberCol = DB::connection('mysql')->selectOne(
            'SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$tenantDb, 'terms', 'number']
        );
        $this->assertSame('NO', $numberCol->IS_NULLABLE, 'terms.number must be NOT NULL on a freshly provisioned tenant');

        $sub = Subscription::where('school_id', $school->id)->first();
        $this->assertNotNull($sub, 'Subscription should be created');
        $this->assertEquals($info['plan'], $sub->plan);
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Seed directly via models (avoids patching every controller for tests)
    // ─────────────────────────────────────────────────────────────────────────

    private function seedCoreData(array &$info): void
    {
        $tenancy = app(TenancyManager::class);
        $tenancy->initialize($info['school']->fresh());

        $year = AcademicYear::create([
            'name' => '2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_current' => true,
        ]);
        $info['academic_year_id'] = $year->id;

        $term = Term::create([
            'academic_year_id' => $year->id,
            'name' => 'Muhula 1',
            'number' => 1,
            'start_date' => '2026-01-15',
            'end_date' => '2026-04-30',
            'is_current' => true,
        ]);
        $info['term_id'] = $term->id;

        $class = SchoolClass::create([
            'name' => 'Darasa la 1',
            'sort_order' => 1,
        ]);
        $info['class_id'] = $class->id;

        $student = Student::create([
            'first_name' => 'Amina',
            'last_name' => 'Mbeki',
            'date_of_birth' => '2015-05-10',
            'gender' => 'female',
            'status' => 'active',
        ]);
        $info['student_id'] = $student->id;

        Enrollment::create([
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'academic_year_id' => $year->id,
            'term_id' => $term->id,
            'admission_number' => 'ADM001',
            'status' => 'active',
            'admitted_at' => now()->toDateString(),
        ]);

        $invoice = Invoice::create([
            'student_id' => $student->id,
            'term_id' => $term->id,
            'academic_year_id' => $year->id,
            'invoice_number' => 'INV-TEST-001',
            'total_amount_cents' => 150000,
            'balance_cents' => 100000,
            'status' => 'partial',
        ]);
        $info['invoice_id'] = $invoice->id;

        Payment::create([
            'student_id' => $student->id,
            'invoice_id' => $invoice->id,
            'amount_cents' => 50000,
            'method' => 'cash',
            'paid_at' => now()->toDateTimeString(),
        ]);

        $tenancy->end();
    }

    private function seedProData(array &$info): void
    {
        $tenancy = app(TenancyManager::class);
        $tenancy->initialize($info['school']->fresh());

        $category = ExpenseCategory::create([
            'name' => 'Stationery',
            'type' => 'operational',
        ]);
        $info['expense_category_id'] = $category->id;

        Expense::create([
            'category_id' => $category->id,
            'description' => 'Pens and pencils',
            'amount_cents' => 20000,
            'expense_date' => now()->toDateString(),
            'status' => 'approved',
        ]);

        Employee::create([
            'staff_number' => 'EMP001',
            'full_name' => 'John Mwalimu',
            'role' => 'teacher',
            'basic_salary_cents' => 500000,
            'hire_date' => '2024-01-01',
            'status' => 'active',
        ]);

        $tenancy->end();
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Endpoint assertions (all via HTTP with X-School-Slug header)
    // ─────────────────────────────────────────────────────────────────────────

    private function assertCoreEndpoints(array $info): void
    {
        $user = $info['accountant'];
        $h = ['X-School-Slug' => $info['slug']];

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/students');
        $r->assertOk()->assertJsonFragment(['first_name' => 'Amina']);

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/invoices');
        $r->assertOk();

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/payments');
        $r->assertOk();

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/academic-years');
        $r->assertOk()->assertJsonFragment(['name' => '2026']);

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/terms');
        $r->assertOk()->assertJsonFragment(['name' => 'Muhula 1']);

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/school-classes');
        $r->assertOk();

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/students/duplicates');
        $r->assertOk()->assertJsonStructure(['groups', 'group_count', 'student_count']);

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/subscription/status');
        $r->assertOk()->assertJsonFragment(['plan' => $info['plan']]);
    }

    private function assertProEndpoints(array $info): void
    {
        $user = $info['accountant'];
        $h = ['X-School-Slug' => $info['slug']];

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/expense-categories');
        $r->assertOk()->assertJsonFragment(['name' => 'Stationery']);

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/expenses');
        $r->assertOk();

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/employees');
        $r->assertOk()->assertJsonFragment(['full_name' => 'John Mwalimu']);

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/suppliers');
        $r->assertOk();

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/payroll');
        $r->assertOk();

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/reports/expenses-vs-collections?year=2026');
        $r->assertOk()->assertJsonStructure(['rows', 'year']);
    }

    private function assertEnterpriseEndpoints(array $info): void
    {
        $user = $info['accountant'];
        $h = ['X-School-Slug' => $info['slug']];

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/inventory/items');
        $r->assertOk();

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/inventory/summary');
        $r->assertOk();

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/stationary');
        $r->assertOk();

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/transport/vehicles');
        $r->assertOk();

        $r = $this->actingAs($user)->withHeaders($h)->getJson('/api/assets');
        $r->assertOk();
    }

    private function assertPlanGates(array $info, string $plan): void
    {
        $user = $info['accountant'];
        $h = ['X-School-Slug' => $info['slug']];

        $proEndpoints = [
            '/api/expense-categories',
            '/api/expenses',
            '/api/employees',
            '/api/suppliers',
            '/api/payroll',
            '/api/assets',
        ];
        $expectedPro = in_array($plan, ['pro', 'enterprise']) ? 200 : 403;
        foreach ($proEndpoints as $endpoint) {
            $r = $this->actingAs($user)->withHeaders($h)->getJson($endpoint);
            $this->assertEquals(
                $expectedPro,
                $r->status(),
                "GET {$endpoint} should return {$expectedPro} for plan={$plan}, got {$r->status()}"
            );
        }

        $enterpriseEndpoints = [
            '/api/inventory/items',
            '/api/transport/vehicles',
        ];
        $expectedEnterprise = $plan === 'enterprise' ? 200 : 403;
        foreach ($enterpriseEndpoints as $endpoint) {
            $r = $this->actingAs($user)->withHeaders($h)->getJson($endpoint);
            $this->assertEquals(
                $expectedEnterprise,
                $r->status(),
                "GET {$endpoint} should return {$expectedEnterprise} for plan={$plan}, got {$r->status()}"
            );
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    //  Cleanup
    // ─────────────────────────────────────────────────────────────────────────

    private function cleanUp(array $info): void
    {
        $school = $info['school']->fresh();

        $tenancy = app(TenancyManager::class);
        if ($tenancy->isInitialized()) {
            $tenancy->end();
        }

        if ($school && $school->database) {
            try {
                DB::connection('mysql')->statement("DROP DATABASE IF EXISTS `{$school->database}`");
            } catch (\Throwable) {
                // best-effort
            }
        }

        if ($school) {
            Subscription::where('school_id', $school->id)->delete();
            User::where('school_id', $school->id)->forceDelete();
            $school->forceDelete();
        }
    }

    private function ensureRoles(): void
    {
        foreach (['superadmin', 'admin', 'accountant', 'owner', 'teacher', 'parent'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }
}
