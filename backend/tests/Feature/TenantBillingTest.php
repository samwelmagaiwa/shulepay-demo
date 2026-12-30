<?php

namespace Tests\Feature;

use App\Actions\ProvisionSchool;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\FeeStructure;
use App\Models\InventoryItem;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\Term;
use App\Models\User;
use App\Services\Billing\InvoiceGenerator;
use App\Services\Inventory\LowStockAlertService;
use App\Services\TenancyManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The billing, receipts, SMS reminders, rollover and low-stock-alert paths in a
 * real per-school tenant database — the ones found by the tenant `school_id`
 * audit to be querying/writing a column that a freshly provisioned school's
 * database does not have.
 *
 * Like the other tenant tests it uses no RefreshDatabase and cleans up after itself.
 */
class TenantBillingTest extends TestCase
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

    public function test_billing_receipts_sms_rollover_and_low_stock_work_in_a_tenant_database(): void
    {
        foreach (['superadmin', 'admin', 'accountant', 'owner', 'teacher', 'parent'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $slug = 'test-bill-'.substr(md5(uniqid()), 0, 6);
        $this->school = School::create([
            'name' => 'Billing Tenant School', 'code' => 'BIL'.rand(100, 999), 'slug' => $slug,
            'level' => 'primary', 'email' => "admin.{$slug}@test.local",
        ]);

        app(ProvisionSchool::class)->execute($this->school, trialDays: 30, trialPlan: 'enterprise');
        Subscription::where('school_id', $this->school->id)->update([
            'status' => 'active', 'plan' => 'enterprise', 'starts_at' => now()->subDays(40), 'expires_at' => now()->addYear(),
        ]);

        $owner = User::create([
            'name' => 'Owner', 'email' => "owner.{$slug}@test.local", 'password' => Hash::make('password'),
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $owner->syncRoles(['admin']);

        $call = fn () => $this->actingAs($owner)->withHeaders(['X-School-Slug' => $slug]);

        // Register a student through the same endpoint the app uses. This alone would
        // 500 before the fix (Enrollment/Invoice/Payment writes assumed a school_id column).
        $tenancy = app(TenancyManager::class);
        $tenancy->initialize($this->school->fresh());
        $year = AcademicYear::create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_current' => true]);
        $term = Term::create(['academic_year_id' => $year->id, 'name' => 'Muhula 1', 'number' => 1, 'start_date' => '2026-01-15', 'end_date' => '2026-04-30', 'is_current' => true]);
        $class = SchoolClass::create(['name' => 'Darasa la 4', 'sort_order' => 4]);
        $classTwo = SchoolClass::create(['name' => 'Darasa la 5', 'sort_order' => 5]);
        $tenancy->end();

        $payload = [
            'first_name' => 'Ali', 'last_name' => 'Juma', 'gender' => 'male', 'date_of_birth' => '2015-05-10',
            'status' => 'active', 'enrollment_date' => '2026-01-10',
            'school_id' => $this->school->id, 'school_class_id' => $class->id,
            'academic_year_id' => $year->id, 'term_id' => $term->id,
            'total_tuition_fee_cents' => 500000,
            'guardians' => [['full_name' => 'Baba Juma', 'phone' => '0700000000', 'relationship' => 'father']],
        ];
        $resp = $call()->postJson('/api/students/register', $payload);
        $studentId = $resp->assertCreated()->json('id');

        $this->assertNotNull($studentId, 'student registration must succeed inside a tenant database');

        // Rollover: preview then execute — this used to 500 against SchoolClass/Enrollment/AcademicYear.
        $call()->getJson("/api/rollover/preview?from_year_id={$year->id}")
            ->assertOk()
            ->assertJsonPath('total', 1);

        $call()->postJson('/api/rollover/execute', [
            'from_year_id' => $year->id,
            'new_year_name' => '2027',
            'promotions' => [['student_id' => $studentId, 'new_school_class_id' => $classTwo->id, 'action' => 'promoted']],
        ])->assertOk()->assertJsonPath('summary.promoted', 1);

        // A term invoice generated by InvoiceGenerator's own path (fee structure required).
        // Called directly (not through an HTTP request), so no one is "logged in" here —
        // auth()->id() must resolve to null, not the central owner's id, which would
        // violate the tenant invoices table's generated_by foreign key.
        Auth::forgetGuards();
        $tenancy->initialize($this->school->fresh());
        FeeStructure::create([
            'school_class_id' => $classTwo->id, 'academic_year_id' => $year->id, 'term_id' => $term->id,
            'name' => 'Tuition', 'is_active' => true,
        ]);
        $student = Student::findOrFail($studentId);
        $invoice = app(InvoiceGenerator::class)->generateForStudent($student, $term, $year);
        $this->assertNotNull($invoice->id);
        $tenancy->end();

        // Recording a payment must not crash — this used to violate the tenant
        // payments table's recorded_by foreign key before the fix.
        $call()->postJson('/api/payments', [
            'invoice_id' => $invoice->id, 'amount_cents' => 10000, 'method' => 'cash',
        ])->assertCreated();

        // A superadmin recording a payment inside this tenant school: their id is real,
        // but only centrally — it does not exist in this school's own users table, so
        // recorded_by must come back null instead of violating the foreign key.
        //
        // The HTTP call just above left the default connection switched to tenant (the
        // request's own InitializeTenancy middleware does not switch back on its own,
        // the way $tenancy->end() below always does) — reset it before creating a
        // central-only user, or this user would be created in the tenant database instead.
        $tenancy->end();
        $superadmin = User::create([
            'name' => 'Super Admin', 'email' => "super.{$slug}@test.local", 'password' => Hash::make('password'), 'is_active' => true,
        ]);
        $superadmin->assignRole('superadmin');
        $this->actingAs($superadmin)->withHeaders(['X-School-Id' => (string) $this->school->id])
            ->postJson('/api/payments', ['invoice_id' => $invoice->id, 'amount_cents' => 10000, 'method' => 'cash'])
            ->assertCreated();
        $tenancy->initialize($this->school->fresh());
        $this->assertNull(DB::connection('tenant')->table('payments')->latest('id')->value('recorded_by'));
        $tenancy->end();

        // Receipt authorization must not crash reading a school_id column that doesn't
        // exist in this tenant database — this used to 500 before the fix.
        $this->assertStringStartsWith('%PDF', $call()->get("/api/students/{$studentId}/statement-receipt")->assertOk()->getContent());

        // SMS reminder blast and log listing must not crash reading $user->school_id.
        $call()->postJson('/api/sms/reminder')->assertOk();
        $call()->getJson('/api/sms/logs')->assertOk();

        // Low-stock alert: item has no school_id column in a tenant DB either.
        $tenancy->initialize($this->school->fresh());
        $item = InventoryItem::create([
            'type' => 'consumable', 'name' => 'Chalk', 'quantity' => 1, 'reorder_level' => 5, 'is_active' => true,
        ]);
        $tenancy->end();

        // Must not throw; whether or not an SMS actually sends depends on SMS being enabled.
        app(LowStockAlertService::class)->alertIfNeeded($item->fresh());
        $this->addToAssertionCount(1);
    }
}
