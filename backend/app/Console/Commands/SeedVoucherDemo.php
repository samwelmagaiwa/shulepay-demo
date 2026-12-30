<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\Expense;
use App\Models\Payroll;
use App\Models\School;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Services\TanzaniaTaxService;
use App\Services\TenancyManager;
use App\Support\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

/**
 * Presentation data for payment vouchers: every kind of voucher has something real behind it.
 * Supplier payments (with withholding tax and EFD numbers) and expenses come from the supplier demo; this adds
 * the school's staff and two payroll months (last month paid, this month waiting), so a salary voucher exists too.
 *
 * Run with:  php artisan vouchers:seed-demo <school-slug>
 * Safe to run twice: staff are matched by staff number, payroll by employee and month.
 */
class SeedVoucherDemo extends Command
{
    protected $signature = 'vouchers:seed-demo {school : the school slug}';

    protected $description = 'Add sample staff, payroll and the supplier/expense data behind the payment vouchers (for demos)';

    private const STAFF = [
        ['ST-001', 'Grace Mwakalinga', 'Head Teacher', 'Administration', 1_800_000],
        ['ST-002', 'Daudi Komba', 'Academic Master', 'Academics', 1_450_000],
        ['ST-003', 'Neema Massawe', 'Senior Teacher', 'Academics', 1_200_000],
        ['ST-004', 'Hamisi Lyimo', 'Teacher', 'Academics', 950_000],
        ['ST-005', 'Zawadi Shayo', 'Teacher', 'Academics', 900_000],
        ['ST-006', 'Salum Mrema', 'Accountant', 'Finance', 1_100_000],
        ['ST-007', 'Rehema Temba', 'School Secretary', 'Administration', 700_000],
        ['ST-008', 'Peter Kisanga', 'Driver', 'Transport', 550_000],
    ];

    /** The first user holding any of these roles; roles a school does not have are skipped (asking for one that is missing throws). */
    private function firstWithRole(array $roles): ?User
    {
        $existing = Role::whereIn('name', $roles)->pluck('name')->all();

        return $existing ? User::role($existing)->first() : null;
    }

    public function handle(): int
    {
        $school = School::where('slug', $this->argument('school'))->first();
        if (! $school) {
            $this->error('School not found');

            return self::FAILURE;
        }

        // Suppliers, bills, approved payments and expenses
        Artisan::call('suppliers:seed-demo', ['school' => $school->slug]);

        if ($school->is_provisioned) {
            app(TenancyManager::class)->initialize($school);
        } else {
            app()->instance('active_school', $school);
        }

        $owner = Tenant::active() ? null : (User::role('admin')->where('school_id', $school->id)->first() ?? User::role('superadmin')->first());
        if ($owner) {
            auth()->setUser($owner);
        }
        $actor = $owner?->id;
        $own = fn (array $a) => Tenant::stripSchoolId($a + ['school_id' => $school->id]);

        $employees = [];
        foreach (self::STAFF as [$no, $name, $role, $dept, $salary]) {
            $employees[] = Employee::firstOrCreate(['staff_number' => $no], $own([
                'full_name' => $name, 'role' => $role, 'department' => $dept,
                'basic_salary_cents' => $salary * 100, 'hire_date' => now()->subYears(2)->toDateString(), 'status' => 'active',
            ]));
        }

        $rates = DB::table('payroll_rates')->first();
        $tax = TanzaniaTaxService::fromRates($rates ? (array) $rates : ['nssf_employee_pct' => 10.0, 'nssf_employer_pct' => 10.0, 'wcf_pct' => 0.50, 'sdl_pct' => 4.50]);

        $made = 0;
        foreach ([[now()->subMonth(), true], [now(), false]] as [$when, $paid]) {
            foreach ($employees as $i => $emp) {
                if (Payroll::where('employee_id', $emp->id)->where('month', $when->month)->where('year', $when->year)->exists()) {
                    continue;
                }
                $basic = (int) $emp->getRawOriginal('basic_salary_cents');
                $allowance = in_array($emp->role, ['Head Teacher', 'Academic Master'], true) ? 150_000 * 100 : ($emp->role === 'Driver' ? 40_000 * 100 : 0);
                $d = $tax->compute($basic + $allowance);
                Payroll::create($own([
                    'employee_id' => $emp->id, 'month' => $when->month, 'year' => $when->year,
                    'basic_salary_cents' => $basic, 'allowances_cents' => $allowance,
                    'paye_cents' => $d['paye_cents'], 'nssf_employee_cents' => $d['nssf_employee_cents'], 'nssf_employer_cents' => $d['nssf_employer_cents'],
                    'wcf_cents' => $d['wcf_cents'], 'sdl_cents' => $d['sdl_cents'],
                    'deductions_cents' => $d['total_employee_deductions_cents'],
                    'net_salary_cents' => $basic + $allowance - $d['total_employee_deductions_cents'],
                    'payment_method' => $i % 3 === 2 ? 'mpesa' : 'bank',
                    'status' => $paid ? 'paid' : 'pending',
                    'payment_date' => $paid ? $when->copy()->endOfMonth()->subDays(2)->toDateString() : null,
                    'recorded_by' => $actor,
                ]));
                $made++;
            }
        }

        // Who prepared and who approved, so the signature block of every voucher carries real names
        $approver = $this->firstWithRole(['admin', 'superadmin']) ?? $owner;
        $preparer = $this->firstWithRole(['accountant', 'head_teacher', 'headmaster']) ?? $approver;
        if ($preparer && $approver) {
            SupplierPayment::where('status', 'approved')->whereNull('recorded_by')->update(['recorded_by' => $preparer->id]);
            SupplierPayment::where('status', 'approved')->whereNull('approved_by')->update(['approved_by' => $approver->id, 'approved_at' => DB::raw('COALESCE(approved_at, created_at)')]);
            Expense::where('status', 'approved')->whereNull('recorded_by')->update(['recorded_by' => $preparer->id]);
            Expense::where('status', 'approved')->whereNull('approved_by')->update(['approved_by' => $approver->id, 'approved_at' => DB::raw('COALESCE(approved_at, created_at)')]);
            Payroll::whereNull('recorded_by')->update(['recorded_by' => $preparer->id]);
        }

        $this->info("school: {$school->name}");
        $this->info('staff: '.count($employees).", payroll entries added: {$made}");
        $this->info('vouchers available: supplier payments '.SupplierPayment::where('status', 'approved')->count()
            .', expenses '.Expense::where('status', 'approved')->count()
            .', salaries '.Payroll::where('status', 'paid')->count());

        return self::SUCCESS;
    }
}
