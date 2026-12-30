<?php

namespace Tests\Feature;

use App\Actions\ProvisionSchool;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Invoice;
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
 * The owner dashboard in a real per-school tenant database — how production runs.
 *
 * Tenant tables carry no school_id, but the dashboard used to filter and group on
 * it, so a freshly provisioned school's dashboard failed with a 500 ("Unknown
 * column 'school_id'"). Provisions an isolated tenant database, then drops it.
 *
 * Like the other tenant tests it uses no RefreshDatabase and cleans up after itself.
 */
class TenantDashboardTest extends TestCase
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
                    // best-effort
                }
            }

            Subscription::where('school_id', $this->school->id)->delete();
            User::where('school_id', $this->school->id)->forceDelete();
            $school?->forceDelete();
        }

        parent::tearDown();
    }

    public function test_a_fresh_tenants_dashboard_loads_empty_then_counts_its_own_data(): void
    {
        foreach (['superadmin', 'admin', 'accountant', 'owner', 'teacher', 'parent'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $slug = 'test-dash-'.substr(md5(uniqid()), 0, 6);
        $this->school = School::create([
            'name' => 'Dashboard Tenant School', 'code' => 'DSH'.rand(100, 999), 'slug' => $slug,
            'level' => 'primary', 'email' => "admin.{$slug}@test.local",
        ]);

        app(ProvisionSchool::class)->execute($this->school, trialDays: 30, trialPlan: 'pro');
        Subscription::where('school_id', $this->school->id)->update([
            'status' => 'active', 'plan' => 'pro', 'starts_at' => now()->subDays(40), 'expires_at' => now()->addYear(),
        ]);

        $owner = User::create([
            'name' => 'Owner', 'email' => "owner.{$slug}@test.local", 'password' => Hash::make('password'),
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $owner->syncRoles(['admin']);

        $call = fn () => $this->actingAs($owner)->withHeaders(['X-School-Slug' => $slug]);

        // A school with no data yet: zeros, not a 500.
        $call()->getJson('/api/dashboard/stats')
            ->assertOk()
            ->assertJsonPath('total_students', 0)
            ->assertJsonPath('unpaid_invoices', 0);
        $call()->getJson('/api/dashboard/unassigned-fees')->assertOk();

        // One pupil with one unpaid invoice.
        $tenancy = app(TenancyManager::class);
        $tenancy->initialize($this->school->fresh());
        $year = AcademicYear::create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_current' => true]);
        $term = Term::create(['academic_year_id' => $year->id, 'name' => 'Muhula 1', 'number' => 1, 'start_date' => '2026-01-15', 'end_date' => '2026-04-30', 'is_current' => true]);
        $class = SchoolClass::create(['name' => 'Darasa la 4', 'sort_order' => 4]);
        $student = Student::create(['first_name' => 'Ali', 'last_name' => 'Juma', 'status' => 'active']);
        Enrollment::create([
            'student_id' => $student->id, 'school_class_id' => $class->id, 'academic_year_id' => $year->id, 'term_id' => $term->id,
            'admission_number' => 'ADM1', 'status' => 'active', 'admitted_at' => '2026-01-10',
        ]);
        Invoice::create([
            'student_id' => $student->id, 'term_id' => $term->id, 'academic_year_id' => $year->id,
            'invoice_number' => 'INV-1', 'total_amount_cents' => 5000000, 'status' => 'unpaid',
        ]);
        $tenancy->end();

        $stats = $call()->getJson('/api/dashboard/stats')->assertOk()->json();

        $this->assertSame(1, $stats['total_students']);
        $this->assertSame(1, $stats['unpaid_invoices']);
        $this->assertCount(1, $stats['school_breakdown']);
        $this->assertSame('Dashboard Tenant School', $stats['school_breakdown'][0]['school']);
        $this->assertSame(1, $stats['school_breakdown'][0]['unpaid_count']);
    }
}
