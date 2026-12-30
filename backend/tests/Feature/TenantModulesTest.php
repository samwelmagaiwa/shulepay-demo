<?php

namespace Tests\Feature;

use App\Actions\ProvisionSchool;
use App\Models\AcademicYear;
use App\Models\Invoice;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Subscription;
use App\Models\Term;
use App\Models\User;
use App\Services\TenancyManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Every school module — fee collection, student management, invoicing, SMS, attendance,
 * expenses, payroll, assets — exercised in a real per-school tenant database, plus a
 * schema-parity check that fails whenever a model gains a column the tenant schema lacks.
 *
 * The tenant migrations were written separately from the central ones, so ~25 tables had
 * drifted: promises, discounts, installments, refunds, SMS logs, petty cash, supplier
 * payments, budgets, assets, the dashboard lock, attendance remarks and the registration
 * invoice lines all returned a 500 in every provisioned school while working centrally.
 *
 * Like the other tenant tests it uses no RefreshDatabase and cleans up after itself.
 */
class TenantModulesTest extends TestCase
{
    private ?School $school = null;

    private bool $centralTransaction = false;

    protected function tearDown(): void
    {
        $tenancy = app(TenancyManager::class);
        if ($tenancy->isInitialized()) {
            $tenancy->end();
        }

        if ($this->centralTransaction) {
            DB::connection('mysql')->rollBack();
        }

        if ($this->school && ! $this->centralTransaction) {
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

    private function seedRoles(): void
    {
        // Surface the real exception message in failure output, not a bare "Server Error".
        config(['app.debug' => true]);
        foreach (['superadmin', 'admin', 'accountant', 'owner', 'teacher', 'teacher_pri', 'parent'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    public function test_every_school_module_works_in_a_tenant_database(): void
    {
        $this->seedRoles();

        $slug = 'test-mod-'.substr(md5(uniqid()), 0, 6);
        $this->school = School::create([
            'name' => 'Modules Tenant School', 'code' => 'MOD'.rand(100, 999), 'slug' => $slug,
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

        $tenancy = app(TenancyManager::class);
        $tenancy->initialize($this->school->fresh());

        // ── Schema parity ─────────────────────────────────────────────────────
        // Models whose table is not in a tenant database are platform tables and are
        // skipped. LedgerEntry/Account are an unfinished double-entry ledger that no
        // route or controller uses.
        $unused = ['LedgerEntry', 'Account'];
        $drift = [];
        foreach (glob(app_path('Models/*.php')) as $file) {
            $name = basename($file, '.php');
            $class = 'App\\Models\\'.$name;
            if (in_array($name, $unused, true) || ! class_exists($class)) {
                continue;
            }
            $model = new $class;
            if (! $model instanceof Model || $model->getConnectionName() === 'mysql') {
                continue;
            }
            $table = $model->getTable();
            if (! Schema::connection('tenant')->hasTable($table)) {
                continue;
            }
            $columns = Schema::connection('tenant')->getColumnListing($table);
            $missing = array_values(array_diff($model->getFillable(), $columns, ['school_id']));
            if ($missing) {
                $drift[] = "{$name} [{$table}] is missing: ".implode(', ', $missing);
            }
        }
        $this->assertSame([], $drift, "Tenant schema has drifted from the models:\n".implode("\n", $drift));

        $year = AcademicYear::create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_current' => true]);
        $term = Term::create(['academic_year_id' => $year->id, 'name' => 'FIRST TERM', 'number' => 1, 'start_date' => '2026-01-15', 'end_date' => '2026-12-30', 'is_current' => true]);
        $term2 = Term::create(['academic_year_id' => $year->id, 'name' => 'SECOND TERM', 'number' => 2, 'start_date' => '2026-01-15', 'end_date' => '2026-12-30', 'is_current' => false]);
        $class = SchoolClass::create(['name' => 'Darasa la 4', 'sort_order' => 4, 'capacity' => 40]);
        $tenancy->end();

        $call = fn () => $this->actingAs($owner)->withHeaders(['X-School-Slug' => $slug]);
        $failures = [];
        $expect = function (string $label, $response, array $accept = [200, 201, 204]) use (&$failures) {
            if (! in_array($response->getStatusCode(), $accept, true)) {
                $failures[] = "{$label} => {$response->getStatusCode()} ".substr((string) ($response->json('message') ?? $response->getContent()), 0, 240);
            }

            return $response;
        };

        // A brand-new student with a first invoice — the most common enrolment path.
        // invoice_lines.fee_item_id used to be missing, so this returned a 500.
        $reg = $expect('student.register(new, first invoice)', $call()->postJson('/api/students/register', [
            'first_name' => 'Ali', 'last_name' => 'Juma', 'gender' => 'male', 'date_of_birth' => '2015-05-10',
            'status' => 'active', 'enrollment_date' => '2026-01-10',
            'school_id' => $this->school->id, 'school_class_id' => $class->id,
            'academic_year_id' => $year->id, 'term_id' => $term->id,
            'total_tuition_fee_cents' => 500000, 'is_existing_student' => false, 'generate_first_invoice' => true,
            'guardians' => [['full_name' => 'Baba Juma', 'phone' => '0700000000', 'relationship' => 'father']],
        ]));
        $studentId = $reg->json('id');
        $this->assertNotNull($studentId, "registration failed:\n".implode("\n", $failures));

        $tenancy->initialize($this->school->fresh());
        $invoiceId = Invoice::query()->where('student_id', $studentId)->value('id');
        $tenancy->end();
        $this->assertNotNull($invoiceId, 'registering a new student must generate the first invoice');

        // Fee collection
        $expect('payment.create', $call()->postJson('/api/payments', ['invoice_id' => $invoiceId, 'amount_cents' => 100000, 'method' => 'cash']));
        $expect('promise.create', $call()->postJson('/api/payment-promises', [
            'student_id' => $studentId, 'invoice_id' => $invoiceId, 'promised_date' => now()->addDays(5)->toDateString(),
            'amount_cents' => 50000, 'notes' => 'after harvest',
        ]));
        $expect('discount.create', $call()->postJson('/api/discounts', ['invoice_id' => $invoiceId, 'amount_cents' => 10000, 'reason' => 'sibling']));
        $expect('installment.create', $call()->postJson('/api/installments', [
            'invoice_id' => $invoiceId, 'total_installments' => 2, 'start_date' => now()->addDays(3)->toDateString(), 'interval_days' => 30,
        ]));
        $expect('refund.create', $call()->postJson('/api/refunds', ['invoice_id' => $invoiceId, 'amount_cents' => 1000, 'reason' => 'overpaid', 'method' => 'cash']));
        $expect('promises.list', $call()->getJson('/api/payment-promises'));
        $expect('installments.list', $call()->getJson('/api/installments'));

        // SMS
        $expect('sms.blast', $call()->postJson('/api/sms/blast', ['student_ids' => [$studentId], 'message' => 'Habari [Jina]']));
        $expect('sms.reminder', $call()->postJson('/api/sms/reminder'));
        $expect('sms.logs', $call()->getJson('/api/sms/logs'));

        // Expenses: petty cash, suppliers, budgets, assets, the fixed-asset register
        $expect('petty-cash.top_up', $call()->postJson('/api/petty-cash', [
            'type' => 'top_up', 'amount_cents' => 100000, 'description' => 'float', 'entry_date' => '2026-02-02',
        ]));
        $expect('petty-cash.expense', $call()->postJson('/api/petty-cash', [
            'type' => 'expense', 'amount_cents' => 20000, 'description' => 'stationery', 'entry_date' => '2026-02-03',
        ]));
        $supplierCats = $expect('supplier.categories', $call()->getJson('/api/suppliers/categories'));
        $supplier = $expect('supplier.create', $call()->postJson('/api/suppliers', ['name' => 'ABC Supplies', 'phone' => '0711111111', 'supplier_category_id' => $supplierCats->json('0.id')]));
        $expect('supplier-payment.create', $call()->postJson('/api/supplier-payments', [
            'supplier_id' => $supplier->json('id') ?? $supplier->json('data.id'), 'amount_cents' => 5000, 'method' => 'cash',
            'payment_date' => '2026-02-02', 'notes' => 'deposit',
        ]));
        $category = $expect('expense-category.create', $call()->postJson('/api/expense-categories', ['name' => 'Utilities', 'type' => 'operational']));
        $expect('expense.create', $call()->postJson('/api/expenses', [
            'category_id' => $category->json('id') ?? $category->json('data.id'), 'amount_cents' => 2000,
            'description' => 'power', 'expense_date' => '2026-02-02',
        ]));
        $expect('budget.create', $call()->postJson('/api/budgets', [
            'academic_year_id' => $year->id, 'name' => 'FY26',
            'items' => [['category' => 'Food', 'description' => 'meals', 'planned_cents' => 100000]],
        ]));
        $expect('budgets.list', $call()->getJson('/api/budgets'));
        $expect('asset.create', $call()->postJson('/api/assets', [
            'asset_tag' => 'AST-1', 'name' => 'Desk', 'category' => 'furniture', 'quantity' => 2, 'purchase_cost_cents' => 100000,
            'purchase_date' => '2026-01-05', 'condition' => 'good', 'status' => 'in_use', 'serial_no' => 'S1',
        ]));
        $expect('inventory.next-tag', $call()->getJson('/api/inventory/next-tag'));
        $expect('report.cash-flow', $call()->getJson('/api/reports/cash-flow'));

        // Payroll
        $employee = $expect('employee.create', $call()->postJson('/api/employees', [
            'staff_number' => 'T001', 'full_name' => 'Mwl Test', 'role' => 'teacher', 'basic_salary_cents' => 80000000, 'hire_date' => '2025-01-01',
        ]));
        $expect('payroll.create', $call()->postJson('/api/payroll', [
            'employee_id' => $employee->json('id') ?? $employee->json('data.id'), 'month' => 2, 'year' => 2026, 'payment_method' => 'cash',
        ]));

        // Edit Student, including its Terms & Payments step. The access checks used to read
        // enrollments.school_id, which a tenant database does not have.
        $expect('student.show', $call()->getJson("/api/students/{$studentId}"));
        $expect('student.update-full', $call()->putJson("/api/students/{$studentId}/full", ['first_name' => 'Alimu']));

        $open = $expect('term-billing.open', $call()->getJson("/api/students/{$studentId}/term-billing"));
        $rows = collect($open->json('terms'))->keyBy('term_number');
        $this->assertNotNull($rows->get(1)['invoice_id'] ?? null, 'the first term shows the invoice registration created');
        $this->assertNull($rows->get(2)['invoice_id'] ?? null, 'the second term was never invoiced, and is offered');

        // The "Add a missing term" card: ids arrive as the strings a <select> yields, and
        // the payment method is left blank.
        $newTerm = [
            'term_id' => (string) $term2->id, 'academic_year_id' => (string) $year->id, 'fee_amount_cents' => 300000,
            'payments' => [['amount_cents' => 100000, 'paid_at' => '2026-02-10', 'method' => null, 'notes' => 'Receipt #9']],
        ];
        $saved = $expect('term-billing.add-missing-term', $call()->putJson("/api/students/{$studentId}/term-billing", ['terms' => [$newTerm]]));
        $this->assertSame(1, $saved->json('invoices_created'));
        $this->assertSame(1, $saved->json('payments_created'));

        $added = collect($saved->json('terms'))->keyBy('term_number')->get(2);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]+-\d{4}-\d{6}$/', (string) $added['invoice_number']);
        $this->assertSame(300000, $added['fee_amount_cents']);
        $this->assertSame(100000, $added['paid_cents']);
        $this->assertSame('partial', $added['status']);

        // Saving what the form now shows (the payment carries its id) must change nothing.
        $again = $expect('term-billing.save-again', $call()->putJson("/api/students/{$studentId}/term-billing", ['terms' => [[
            'term_id' => $term2->id, 'academic_year_id' => $year->id, 'fee_amount_cents' => 300000,
            'payments' => [['id' => $added['payments'][0]['id'], 'amount_cents' => 100000, 'paid_at' => '2026-02-10']],
        ]]]));
        $this->assertSame(0, $again->json('invoices_created'));
        $this->assertSame(0, $again->json('payments_created'));

        // Student management: the registration wizard's draft, and the owner's dashboard lock
        $expect('student-draft.create', $call()->postJson('/api/student-drafts', [
            'school_id' => $this->school->id, 'current_step' => 1, 'first_name' => 'Draft', 'last_name' => 'Kid',
        ]));
        $expect('student-drafts.list', $call()->getJson('/api/student-drafts'));
        $expect('dashboard-lock.create', $call()->postJson('/api/dashboard/lock', ['code' => '1234', 'code_confirmation' => '1234']));

        // Attendance: the owner can view it (previously a 403) and a teacher can mark it
        // (previously a 500 — attendances.remarks was missing).
        $expect('attendance.register(owner)', $call()->getJson("/api/attendance/register?school_class_id={$class->id}&date=2026-02-03"));
        $tenancy->end();
        $teacher = User::create([
            'name' => 'Teacher', 'email' => "teacher.{$slug}@test.local", 'password' => Hash::make('password'),
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $teacher->syncRoles(['teacher_pri']);
        $expect('attendance.mark(teacher)', $this->actingAs($teacher)->withHeaders(['X-School-Slug' => $slug])->postJson('/api/attendance/bulk-mark', [
            'school_class_id' => $class->id, 'date' => '2026-02-03',
            'records' => [['student_id' => $studentId, 'status' => 'late', 'remarks' => 'bus']],
        ]));

        $this->assertSame([], $failures, "Tenant module failures:\n".implode("\n", $failures));

        $tenancy->initialize($this->school->fresh());
        $this->assertSame(1, DB::connection('tenant')->table('invoices')->where('student_id', $studentId)->where('term_id', $term2->id)->count());
        $this->assertSame('Alimu', DB::connection('tenant')->table('students')->where('id', $studentId)->value('first_name'));
        $this->assertSame('bus', DB::connection('tenant')->table('attendances')->value('remarks'));
        $this->assertSame(
            ['top_up', 'expense'],
            DB::connection('tenant')->table('petty_cash_entries')->orderBy('id')->pluck('type')->all()
        );
        $this->assertSame(80000, (int) DB::connection('tenant')->table('petty_cash_entries')->orderByDesc('id')->value('balance_after_cents'));
        $tenancy->end();
    }

    public function test_discounts_and_promises_work_in_the_central_database(): void
    {
        $this->seedRoles();
        DB::connection('mysql')->beginTransaction();
        $this->centralTransaction = true;

        $slug = 'test-cen-'.substr(md5(uniqid()), 0, 6);
        $this->school = School::create([
            'name' => 'Central Modules School', 'code' => 'CEN'.rand(100, 999), 'slug' => $slug,
            'level' => 'primary', 'email' => "admin.{$slug}@test.local",
        ]);
        Subscription::create([
            'school_id' => $this->school->id, 'plan' => 'enterprise', 'status' => 'active',
            'starts_at' => now()->subDays(40), 'expires_at' => now()->addYear(),
        ]);
        $owner = User::create([
            'name' => 'Owner', 'email' => "owner.{$slug}@test.local", 'password' => Hash::make('password'),
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $owner->syncRoles(['admin']);

        $year = AcademicYear::create(['school_id' => $this->school->id, 'name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_current' => true]);
        $term = Term::create(['school_id' => $this->school->id, 'academic_year_id' => $year->id, 'name' => 'FIRST TERM', 'number' => 1, 'start_date' => '2026-01-15', 'end_date' => '2026-12-30', 'is_current' => true]);
        $class = SchoolClass::create(['school_id' => $this->school->id, 'name' => 'Darasa la 4', 'sort_order' => 4]);

        $reg = $this->actingAs($owner)->postJson('/api/students/register', [
            'first_name' => 'Ali', 'last_name' => 'Juma', 'gender' => 'male', 'date_of_birth' => '2015-05-10',
            'status' => 'active', 'enrollment_date' => '2026-01-10',
            'school_id' => $this->school->id, 'school_class_id' => $class->id,
            'academic_year_id' => $year->id, 'term_id' => $term->id,
            'total_tuition_fee_cents' => 500000, 'is_existing_student' => false, 'generate_first_invoice' => true,
            'guardians' => [['full_name' => 'Baba Juma', 'phone' => '0700000000', 'relationship' => 'father']],
        ])->assertCreated();
        $invoiceId = Invoice::query()->where('student_id', $reg->json('id'))->value('id');
        $this->assertNotNull($invoiceId);

        // discounts.applied_at was written by the model and controller but never created.
        $this->actingAs($owner)->postJson('/api/discounts', ['invoice_id' => $invoiceId, 'amount_cents' => 10000, 'reason' => 'sibling'])->assertCreated();
        $this->actingAs($owner)->postJson('/api/payment-promises', [
            'student_id' => $reg->json('id'), 'invoice_id' => $invoiceId, 'promised_date' => now()->addDays(5)->toDateString(), 'amount_cents' => 50000,
        ])->assertCreated();
    }
}
