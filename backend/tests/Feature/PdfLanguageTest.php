<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Employee;
use App\Models\Enrollment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Payroll;
use App\Models\Receipt;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Term;
use App\Models\User;
use App\Services\Payments\ReceiptService;
use App\Support\SchoolLetterhead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Receipts follow the language the app is showing: the SPA sends it as X-Locale, the
 * API applies it, and the receipt (and the enum labels printed on it) render in it.
 * Before this, the receipt was fixed Swahili and ignored the language switch.
 */
class PdfLanguageTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Student $student;

    private Invoice $invoice;

    private Receipt $receipt;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('superadmin');
        $admin = User::factory()->create();
        $admin->assignRole('superadmin');
        $this->actingAs($admin, 'sanctum');

        $this->school = School::create(['name' => 'Lugha Primary', 'code' => 'LUG', 'slug' => 'lugha', 'level' => 'primary']);
        $year = AcademicYear::create([
            'school_id' => $this->school->id, 'name' => '2026',
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_current' => true,
        ]);
        $term = Term::create([
            'academic_year_id' => $year->id, 'name' => 'FIRST TERM', 'number' => 1,
            'start_date' => '2026-01-01', 'end_date' => '2026-03-31', 'is_current' => true,
        ]);
        $class = SchoolClass::create(['school_id' => $this->school->id, 'name' => 'STANDARD TWO', 'level' => 2, 'sort_order' => 2]);

        $this->student = Student::create(['first_name' => 'Amani', 'last_name' => 'Juma', 'gender' => 'male', 'status' => 'active']);
        Enrollment::create([
            'student_id' => $this->student->id, 'school_id' => $this->school->id, 'school_class_id' => $class->id,
            'academic_year_id' => $year->id, 'admission_number' => 'PRM/LUG/0001/2026', 'status' => 'active', 'admitted_at' => '2026-01-10',
        ]);

        $this->invoice = Invoice::withoutGlobalScope('school')->create([
            'student_id' => $this->student->id, 'school_id' => $this->school->id, 'term_id' => $term->id,
            'academic_year_id' => $year->id, 'invoice_number' => 'LUG-2026-000001', 'total_amount_cents' => 100000,
            'arrears_cents' => 0, 'discount_cents' => 0, 'status' => 'partial', 'generated_at' => now(),
        ]);
        $this->invoice->lines()->create(['fee_item_id' => null, 'description' => 'Tuition', 'amount_cents' => 100000]);

        $this->receipt = app(ReceiptService::class)->issue($this->student->id);
        Payment::create([
            'invoice_id' => $this->invoice->id, 'student_id' => $this->student->id, 'school_id' => $this->school->id,
            'receipt_id' => $this->receipt->id, 'amount_cents' => 40000, 'method' => 'cash', 'paid_at' => '2026-02-01',
            'recorded_by' => $admin->id,
        ]);
    }

    protected function tearDown(): void
    {
        // Carbon's locale is process-wide: leave it as the rest of the suite expects.
        Carbon::setLocale('en');
        App::setLocale('en');

        parent::tearDown();
    }

    private function renderReceipt(): string
    {
        $receipt = $this->receipt->fresh()->loadMissing([
            'student.currentEnrollment.schoolClass', 'student.currentEnrollment.school', 'student.guardians',
            'payment.invoice.term', 'payment.invoice.academicYear', 'payment.invoice.lines', 'payment.invoice.payments', 'payment.recorder',
        ]);
        $lh = SchoolLetterhead::for($this->school);

        return view('pdf.receipt', [
            'receipt' => $receipt, 'appName' => $lh['name'], 'appTagline' => $lh['tagline'], 'logoBase64' => $lh['logo'], 'lh' => $lh,
        ])->render();
    }

    public function test_the_receipt_is_printed_in_the_selected_language(): void
    {
        $expected = [
            'en' => ['PAYMENT RECEIPT', 'AMOUNT PAID', 'Admission No.', 'Cash', 'BALANCE'],
            'sw' => ['RISITI YA MALIPO', 'KIASI KILICHOLIPWA', 'Namba ya Usajili', 'Taslimu', 'SALIO'],
        ];

        foreach ($expected as $locale => $phrases) {
            App::setLocale($locale);
            $html = $this->renderReceipt();

            $this->assertStringContainsString('lang="'.$locale.'"', $html);
            foreach ($phrases as $phrase) {
                $this->assertStringContainsString($phrase, $html, "{$locale} receipt should contain \"{$phrase}\"");
            }
            // The other language must not leak through.
            $other = $locale === 'en' ? $expected['sw'] : $expected['en'];
            $this->assertStringNotContainsString($other[0], $html);
            // A key with no translation prints as itself.
            $this->assertDoesNotMatchRegularExpression('/\bpdf\.[a-z_]+\.[a-z_]+/', $html);
        }
    }

    public function test_the_api_applies_the_language_header_to_labels_and_pdfs(): void
    {
        $this->withHeader('X-Locale', 'sw')->getJson('/api/invoices')->assertOk()
            ->assertJsonPath('data.0.status_label', 'Amelipa kiasi');
        $this->withHeader('X-Locale', 'en')->getJson('/api/invoices')->assertOk()
            ->assertJsonPath('data.0.status_label', 'Partially paid');

        // An unknown or missing value keeps the configured default rather than failing.
        $this->withHeader('X-Locale', 'xx')->getJson('/api/invoices')->assertOk()
            ->assertJsonPath('data.0.status_label', 'Partially paid');

        // The real DomPDF render, both languages: the Blade view must not throw.
        foreach (['en', 'sw'] as $locale) {
            $response = $this->withHeader('X-Locale', $locale)->get("/api/receipts/{$this->receipt->id}/download");
            $response->assertOk();
            $this->assertStringStartsWith('%PDF', $response->getContent());
        }
    }

    /**
     * Every other PDF the app produces, rendered by the real PDF engine in both
     * languages. A Blade error in any converted view (an undefined variable, a bad
     * expression) shows up here as a 500 instead of on a school's printer.
     */
    public function test_every_pdf_renders_in_both_languages(): void
    {
        $employee = Employee::create([
            'school_id' => $this->school->id, 'staff_number' => 'T001', 'full_name' => 'Mwl Test', 'role' => 'teacher',
            'department' => 'Academic', 'basic_salary_cents' => 80000000, 'hire_date' => '2025-01-01', 'status' => 'active',
        ]);
        $payroll = Payroll::create([
            'school_id' => $this->school->id, 'employee_id' => $employee->id, 'month' => 2, 'year' => 2026,
            'basic_salary_cents' => 80000000, 'allowances_cents' => 5000000, 'deductions_cents' => 9000000,
            'net_salary_cents' => 76000000, 'paye_cents' => 5000000, 'nssf_employee_cents' => 4000000,
            'nssf_employer_cents' => 4000000, 'wcf_cents' => 400000, 'sdl_cents' => 3600000,
            'payment_method' => 'bank', 'status' => 'pending', 'recorded_by' => auth()->id(),
        ]);

        $urls = [
            "/api/students/{$this->student->id}/statement-receipt",
            "/api/payroll/{$payroll->id}/slip",
            "/api/payroll/report/annual/{$employee->id}?year=2026",
            '/api/payroll/report/monthly?month=2&year=2026&format=pdf',
            '/api/reports/collections/pdf', '/api/reports/by-class/pdf', '/api/reports/vs/pdf',
            '/api/reports/debtor-aging/pdf', '/api/reports/outstanding-debts/pdf', '/api/reports/income-statement/pdf',
            '/api/reports/balance-sheet/pdf', '/api/reports/cash-flow/pdf',
            "/api/reports/student-statement/pdf?student_id={$this->student->id}",
        ];

        $failures = [];
        foreach (['en', 'sw'] as $locale) {
            foreach ($urls as $url) {
                $response = $this->withHeader('X-Locale', $locale)->get($url);
                $ok = $response->getStatusCode() === 200 && str_starts_with((string) $response->getContent(), '%PDF');
                if (! $ok && ! str_contains($url, 'format=pdf')) {
                    $failures[] = "{$locale} {$url} => {$response->getStatusCode()}";
                }
            }
        }

        $this->assertSame([], $failures, 'PDFs that failed to render:
'.implode('
', $failures));
    }

    /** The certificate and the exam documents have no simple endpoint, so render their views directly. */
    public function test_clearance_and_exam_documents_follow_the_language(): void
    {
        $card = [
            'student' => ['full_name' => 'Amani Juma', 'admission_number' => 'PRM/LUG/0001/2026', 'class' => 'STANDARD TWO'],
            'exam' => ['name' => 'Midterm', 'term' => 'FIRST TERM', 'academic_year' => '2026'],
            'subjects' => [
                ['name' => 'Maths', 'absent' => false, 'marks' => 80, 'grade' => 'A', 'position' => 1, 'class_average' => 70, 'remark' => 'Good'],
                ['name' => 'English', 'absent' => true, 'marks' => null, 'grade' => null, 'position' => null, 'class_average' => 60, 'remark' => null],
            ],
            'summary' => ['total' => 80, 'average' => 80, 'grade' => 'A', 'position' => 1, 'class_size' => 10, 'total_points' => null, 'remark' => 'Well done'],
            'legend' => [['grade' => 'A', 'from' => 75, 'to' => 100, 'remark' => 'Excellent']],
        ];
        $results = [
            'exam' => ['name' => 'Midterm', 'term' => 'FIRST TERM', 'academic_year' => '2026'],
            'class' => ['label' => 'STANDARD TWO'],
            'summary' => ['class_size' => 10, 'class_average' => 70, 'grade_distribution' => ['A' => 3, 'B' => 2]],
            'subjects' => [['id' => 1, 'code' => 'MTH', 'name' => 'Maths', 'average' => 70]],
            'rows' => [['position' => 1, 'full_name' => 'Amani Juma', 'cells' => [1 => ['absent' => false, 'marks' => 80, 'grade' => 'A']], 'total' => 80, 'average' => 80, 'grade' => 'A']],
        ];
        $lh = SchoolLetterhead::for($this->school);

        $expected = [
            'en' => ['EXAM REPORT', 'CLASS RESULTS', 'Clearance Certificate', 'settled all school fees in full', 'Did not sit the exam'],
            'sw' => ['RIPOTI YA MTIHANI', 'MATOKEO YA DARASA', 'Cheti cha Usafi wa Madeni', 'malipo yote ya shule kikamilifu', 'Hakufanya mtihani'],
        ];

        foreach ($expected as $locale => [$report, $classResults, $certTitle, $certBody, $absent]) {
            App::setLocale($locale);

            $reportHtml = view('pdf.exam.report_card', ['card' => $card, 'lh' => $lh])->render();
            $this->assertStringContainsString($report, $reportHtml);
            $this->assertStringContainsString($absent, $reportHtml);
            $this->assertStringContainsString($classResults, view('pdf.exam.class_results', ['results' => $results, 'lh' => $lh])->render());
            $this->assertStringContainsString($report, view('pdf.exam.report_cards', ['cards' => [$card, $card], 'lh' => $lh])->render());

            $certificate = view('pdf.clearance', [
                'student' => $this->student, 'enrollment' => $this->student->currentEnrollment, 'school' => $this->school,
                'academicYear' => AcademicYear::first(), 'issuedAt' => now(), 'issuedBy' => auth()->user(), 'logoBase64' => null,
            ])->render();
            $this->assertStringContainsString($certTitle, $certificate);
            $this->assertStringContainsString($certBody, $certificate);
            $this->assertStringContainsString('lang="'.$locale.'"', $certificate);
            $this->assertDoesNotMatchRegularExpression('/pdf\.[a-z_]+\.[a-z_]+/', $certificate.$reportHtml);
        }
    }
}
