<?php

namespace App\Ai;

use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\Budget;
use App\Models\Discount;
use App\Models\Employee;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FeeStructure;
use App\Models\GoodsReceipt;
use App\Models\Guardian;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Payroll;
use App\Models\PettyCash;
use App\Models\Refund;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SupplierBill;
use App\Models\SupplierPayment;
use App\Models\Term;
use App\Models\User;
use App\Services\Attendance\AttendanceHistoryService;
use App\Services\Budget\BudgetActuals;
use App\Services\Exam\ExamAnalysisService;
use App\Services\Exam\ExamCommentService;
use App\Services\Exam\ExamProgressService;
use App\Services\Exam\ExamResultsService;
use App\Services\Exam\ExamScope;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AiToolExecutor
{
    public function __construct(private User $user) {}

    public function execute(string $name, array $args): array
    {
        try {
            return match ($name) {
                'get_payment_summary' => $this->paymentSummary($args),
                'get_unpaid_invoices' => $this->unpaidInvoices($args),
                'get_invoice_stats' => $this->invoiceStats($args),
                'get_expense_summary' => $this->expenseSummary($args),
                'get_expenses_list' => $this->expensesList($args),
                'get_petty_cash_summary' => $this->pettyCashSummary($args),
                'get_recent_payments' => $this->recentPayments($args),
                'get_fee_structures' => $this->feeStructures($args),
                'get_student_stats' => $this->studentStats($args),
                'get_class_distribution' => $this->classDistribution($args),
                'get_student_list' => $this->studentList($args),
                'get_new_enrollments' => $this->newEnrollments($args),
                'get_academic_years' => $this->academicYears(),
                'get_exam_list' => $this->examList($args),
                'get_exam_results_summary' => $this->examResultsSummary($args),
                'get_top_students' => $this->topStudents($args),
                'get_subject_averages' => $this->subjectAverages($args),
                'get_exam_progress' => $this->examProgress($args),
                'get_exam_analysis' => $this->examAnalysis($args),
                'get_exam_comments_status' => $this->examCommentsStatus($args),
                'get_student_exam_history' => $this->studentExamHistory($args),
                'get_payroll_summary' => $this->payrollSummary($args),
                'get_employee_list' => $this->employeeList($args),
                'get_supplier_outstanding' => $this->supplierOutstanding($args),
                'get_supplier_spend' => $this->supplierSpend($args),
                'get_recent_purchases' => $this->recentPurchases($args),
                // School
                'get_school_overview' => $this->schoolOverview(),
                'get_class_list' => $this->classList($args),
                'get_current_term' => $this->currentTerm(),
                'get_subject_list' => $this->subjectList($args),
                // Attendance
                'get_attendance_summary' => $this->attendanceSummary($args),
                'get_student_attendance' => $this->studentAttendance($args),
                'get_attendance_absentees' => $this->attendanceAbsentees($args),
                'get_low_attendance_students' => $this->lowAttendanceStudents($args),
                // Reporting / deep finance
                'get_revenue_trend' => $this->revenueTrend($args),
                'get_budget_summary' => $this->budgetSummary($args),
                'get_budget_forecast' => $this->budgetForecast($args),
                'get_budget_history' => $this->budgetHistory($args),
                'get_discount_summary' => $this->discountSummary($args),
                'get_refund_summary' => $this->refundSummary($args),
                'get_student_financial_summary' => $this->studentFinancialSummary($args),
                'get_guardian_list' => $this->guardianList($args),
                // Super admin — subscriptions & schools
                'get_all_schools' => $this->allSchools($args),
                'get_school_detail' => $this->schoolDetail($args),
                'get_subscription_overview' => $this->subscriptionOverview(),
                'get_expiring_subscriptions' => $this->expiringSubscriptions($args),
                'get_expired_subscriptions' => $this->expiredSubscriptions(),
                'get_subscription_payments' => $this->subscriptionPayments($args),
                'get_trial_schools' => $this->trialSchools(),
                'get_subscription_revenue_trend' => $this->subscriptionRevenueTrend($args),
                default => ['error' => "Unknown tool: {$name}"],
            };
        } catch (\Throwable $e) {
            Log::error("AI tool [{$name}] failed", [
                'error' => $e->getMessage(),
                'file' => $e->getFile().':'.$e->getLine(),
            ]);

            return ['error' => 'Could not retrieve data: '.$e->getMessage()];
        }
    }

    // ─── Finance ────────────────────────────────────────────────────────────────

    private function paymentSummary(array $a): array
    {
        $from = $a['from_date'] ?? now()->startOfMonth()->toDateString();
        $to = $a['to_date'] ?? now()->toDateString();

        $q = Payment::whereBetween('paid_at', [$from, $to.' 23:59:59']);
        $total = $q->sum('amount_cents') / 100;
        $count = $q->count();

        $byMethod = Payment::whereBetween('paid_at', [$from, $to.' 23:59:59'])
            ->selectRaw('method, SUM(amount_cents)/100 as total, COUNT(*) as count')
            ->groupBy('method')
            ->get()
            ->map(fn ($r) => [
                'method' => $r->method instanceof \BackedEnum ? $r->method->value : $r->method,
                'total' => 'TZS '.number_format($r->total),
                'count' => $r->count,
            ])->values()->toArray();

        return [
            'period' => "{$from} to {$to}",
            'total_collected' => 'TZS '.number_format($total),
            'transaction_count' => $count,
            'by_method' => $byMethod,
        ];
    }

    private function unpaidInvoices(array $a): array
    {
        $statuses = match ($a['status'] ?? 'both') {
            'unpaid' => ['unpaid'],
            'partial' => ['partial'],
            default => ['unpaid', 'partial'],
        };

        // Eager-load payments so balanceDueCents() doesn't trigger N+1 queries
        $q = Invoice::with(['student', 'student.enrollments.schoolClass', 'payments'])
            ->whereIn('status', $statuses)
            ->latest();

        if (! empty($a['class_name'])) {
            $q->whereHas('student.enrollments.schoolClass', fn ($c) => $c->where('name', 'like', '%'.$a['class_name'].'%'));
        }

        $rows = $q->limit($a['limit'] ?? 20)->get()->map(fn ($inv) => [
            'student' => optional($inv->student)->first_name.' '.optional($inv->student)->last_name,
            'class' => $inv->student?->enrollments?->last()?->schoolClass?->name,
            'balance' => 'TZS '.number_format($inv->balanceDueCents() / 100),
            'status' => $inv->status instanceof \BackedEnum ? $inv->status->value : $inv->status,
            'due_date' => optional($inv->due_date)->format('d M Y'),
        ])->toArray();

        return ['count' => count($rows), 'invoices' => $rows];
    }

    private function invoiceStats(array $a): array
    {
        $q = Invoice::query();
        if (! empty($a['term_id'])) {
            $q->where('term_id', $a['term_id']);
        }
        if (! empty($a['academic_year_id'])) {
            $q->where('academic_year_id', $a['academic_year_id']);
        }

        $stats = $q->selectRaw(
            'COUNT(*) as total,
             SUM(CASE WHEN status="paid"    THEN 1 ELSE 0 END) as paid_count,
             SUM(CASE WHEN status="unpaid"  THEN 1 ELSE 0 END) as unpaid_count,
             SUM(CASE WHEN status="partial" THEN 1 ELSE 0 END) as partial_count,
             SUM(total_amount_cents)/100 as total_invoiced'
        )->first();

        $collected = Payment::sum('amount_cents') / 100;

        return [
            'total_invoices' => (int) $stats->total,
            'paid' => (int) $stats->paid_count,
            'unpaid' => (int) $stats->unpaid_count,
            'partial' => (int) $stats->partial_count,
            'total_invoiced' => 'TZS '.number_format($stats->total_invoiced ?? 0),
            'total_collected' => 'TZS '.number_format($collected),
            'total_outstanding' => 'TZS '.number_format(max(0, ($stats->total_invoiced ?? 0) - $collected)),
        ];
    }

    private function expenseSummary(array $a): array
    {
        $from = $a['from_date'] ?? now()->startOfMonth()->toDateString();
        $to = $a['to_date'] ?? now()->toDateString();

        $money = fn ($cents) => 'TZS '.number_format($cents / 100);
        $scope = fn () => Expense::whereBetween('expense_date', [$from, $to])
            ->when(! empty($a['vendor']), fn ($q) => $q->where('vendor', 'like', '%'.$a['vendor'].'%'))
            ->when(! empty($a['category_name']), fn ($q) => $q->whereHas('category', fn ($c) => $c->where('name', 'like', '%'.$a['category_name'].'%')));

        $by = $scope()->selectRaw('status, payment_mode, COUNT(*) AS n, SUM(amount_cents) AS cents')->groupBy('status', 'payment_mode')->get();
        $approved = $by->where('status', 'approved');
        $pending = $by->where('status', 'pending');

        $group = in_array($a['group_by'] ?? 'category', ['category', 'vendor', 'payment_mode', 'month'], true) ? ($a['group_by'] ?? 'category') : 'category';
        $key = match ($group) {
            'vendor' => "COALESCE(NULLIF(vendor, ''), 'No vendor')",
            'payment_mode' => 'payment_mode',
            'month' => "DATE_FORMAT(expense_date, '%Y-%m')",
            default => 'category_id',
        };
        $rows = $scope()->where('status', 'approved')->selectRaw("$key AS k, SUM(amount_cents) AS cents, COUNT(*) AS n")->groupBy('k')->orderByDesc('cents')->limit(25)->get();
        $names = $group === 'category' ? ExpenseCategory::whereIn('id', $rows->pluck('k'))->pluck('name', 'id') : collect();
        $breakdown = $rows->map(fn ($r) => [
            $group => match ($group) {
                'category' => $names[$r->k] ?? 'Uncategorised',
                'payment_mode' => $r->k === 'credit' ? 'credit (still owed)' : 'paid',
                default => $r->k,
            },
            'total' => $money($r->cents),
            'count' => (int) $r->n,
        ])->values()->toArray();

        return [
            'period' => "{$from} to {$to}",
            'note' => 'Only approved expenses count as spent. Credit purchases are approved spending that is still owed to suppliers.',
            'grand_total' => $money($approved->sum('cents')),
            'paid_now' => $money($approved->where('payment_mode', '!=', 'credit')->sum('cents')),
            'on_credit_owed_to_suppliers' => $money($approved->where('payment_mode', 'credit')->sum('cents')),
            'approved_count' => (int) $approved->sum('n'),
            'waiting_for_approval' => ['count' => (int) $pending->sum('n'), 'total' => $money($pending->sum('cents'))],
            'rejected_count' => (int) $by->where('status', 'rejected')->sum('n'),
            'grouped_by' => $group,
            'breakdown' => $breakdown,
            'by_category' => $group === 'category' ? $breakdown : [],
        ];
    }

    private function expensesList(array $a): array
    {
        $limit = max(1, min(50, (int) ($a['limit'] ?? 15)));
        $q = Expense::with(['category:id,name', 'recorder:id,name', 'approver:id,name'])
            ->when(! empty($a['status']), fn ($q) => $q->where('status', $a['status']))
            ->when(! empty($a['payment_mode']), fn ($q) => $q->where('payment_mode', $a['payment_mode'] === 'credit' ? 'credit' : 'paid'))
            ->when(! empty($a['from_date']), fn ($q) => $q->where('expense_date', '>=', $a['from_date']))
            ->when(! empty($a['to_date']), fn ($q) => $q->where('expense_date', '<=', $a['to_date']))
            ->when(! empty($a['search']), function ($q) use ($a) {
                $t = '%'.addcslashes($a['search'], '%_\\').'%';
                $q->where(fn ($w) => $w->where('description', 'like', $t)->orWhere('vendor', 'like', $t)->orWhere('receipt_reference', 'like', $t)->orWhere('notes', 'like', $t));
            });
        $total = (clone $q)->count();
        $sum = (clone $q)->sum('amount_cents');
        $rows = $q->latest('expense_date')->latest('id')->limit($limit)->get();

        return [
            'matching' => $total,
            'shown' => $rows->count(),
            'total_of_matching' => 'TZS '.number_format($sum / 100),
            'expenses' => $rows->map(fn ($e) => array_filter([
                'date' => $e->expense_date?->toDateString(),
                'description' => $e->description,
                'amount' => 'TZS '.number_format($e->amount_cents->tzs()),
                'category' => $e->category?->name,
                'vendor' => $e->vendor,
                'receipt_reference' => $e->receipt_reference,
                'payment' => $e->payment_mode === 'credit' ? 'on credit' : 'paid',
                'status' => $e->status,
                'recorded_by' => $e->recorder?->name,
                'decided_by' => $e->approver?->name,
                'rejection_reason' => $e->rejection_reason,
            ], fn ($v) => $v !== null && $v !== ''))->values()->toArray(),
        ];
    }

    private function pettyCashSummary(array $a): array
    {
        // Table: petty_cash_entries; date column: entry_date; types: top_up / expense
        $q = PettyCash::query();
        if (! empty($a['from_date'])) {
            $q->where('entry_date', '>=', $a['from_date']);
        }
        if (! empty($a['to_date'])) {
            $q->where('entry_date', '<=', $a['to_date']);
        }

        $topups = (clone $q)->where('type', 'top_up')->sum('amount_cents') / 100;
        $spent = (clone $q)->where('type', 'expense')->sum('amount_cents') / 100;
        $balance = PettyCash::latest('entry_date')->value('balance_after_cents');

        return [
            'total_topups' => 'TZS '.number_format($topups),
            'total_spent' => 'TZS '.number_format($spent),
            'current_balance' => 'TZS '.number_format(($balance ?? 0) / 100),
        ];
    }

    private function recentPayments(array $a): array
    {
        $q = Payment::with('student')->latest('paid_at');

        if (! empty($a['date'])) {
            $date = $a['date'] === 'today' ? now()->toDateString() : $a['date'];
            $q->whereDate('paid_at', $date);
        }

        $rows = $q->limit($a['limit'] ?? 10)->get()->map(fn ($p) => [
            'student' => optional($p->student)->first_name.' '.optional($p->student)->last_name,
            // amount_cents is cast to Money object; call ->cents() before arithmetic
            'amount' => 'TZS '.number_format($p->amount_cents->cents() / 100),
            'method' => $p->method instanceof \BackedEnum ? $p->method->value : $p->method,
            'date' => optional($p->paid_at)->format('d M Y H:i'),
        ])->toArray();

        return ['payments' => $rows, 'count' => count($rows)];
    }

    private function feeStructures(array $a): array
    {
        // Relationship is feeItems() not items(); amount_cents is Money-cast → use ->cents()
        $q = FeeStructure::with('feeItems');
        if (! empty($a['term_id'])) {
            $q->where('term_id', $a['term_id']);
        }

        $structures = $q->get()->map(fn ($fs) => [
            'name' => $fs->name,
            'total' => 'TZS '.number_format($fs->feeItems->sum(fn ($i) => $i->amount_cents->cents()) / 100),
            'fee_items' => $fs->feeItems->map(fn ($i) => [
                'name' => $i->name,
                'amount' => 'TZS '.number_format($i->amount_cents->cents() / 100),
            ])->toArray(),
        ])->toArray();

        return ['fee_structures' => $structures, 'count' => count($structures)];
    }

    // ─── Students ───────────────────────────────────────────────────────────────

    private function studentStats(array $a): array
    {
        // Clone from base query each time — never mutate $q between counts
        $base = Enrollment::query();
        if (! empty($a['academic_year_id'])) {
            $base->where('academic_year_id', $a['academic_year_id']);
        }

        $total = (clone $base)->count();
        $active = (clone $base)->where('status', 'active')->count();
        $boys = (clone $base)->whereHas('student', fn ($s) => $s->where('gender', 'male'))->count();
        $girls = (clone $base)->whereHas('student', fn ($s) => $s->where('gender', 'female'))->count();
        $activeBoys = (clone $base)->where('status', 'active')->whereHas('student', fn ($s) => $s->where('gender', 'male'))->count();
        $activeGirls = (clone $base)->where('status', 'active')->whereHas('student', fn ($s) => $s->where('gender', 'female'))->count();

        return [
            'total_enrolled' => $total,
            'active' => $active,
            'inactive' => $total - $active,
            'boys_total' => $boys,
            'girls_total' => $girls,
            'active_boys' => $activeBoys,
            'active_girls' => $activeGirls,
        ];
    }

    private function classDistribution(array $a): array
    {
        $q = Enrollment::select('school_class_id', DB::raw('COUNT(*) as count'))
            ->groupBy('school_class_id')
            ->with('schoolClass');

        if (! empty($a['academic_year_id'])) {
            $q->where('academic_year_id', $a['academic_year_id']);
        }

        $classes = $q->get()->map(fn ($r) => [
            'class' => $r->schoolClass?->name ?? 'Unknown',
            'count' => $r->count,
        ])->sortByDesc('count')->values()->toArray();

        return ['classes' => $classes, 'total_classes' => count($classes)];
    }

    private function studentList(array $a): array
    {
        $q = Student::with(['enrollments.schoolClass'])
            ->where('status', $a['status'] ?? 'active');

        if (! empty($a['search'])) {
            $q->where(fn ($s) => $s
                ->where('first_name', 'like', '%'.$a['search'].'%')
                ->orWhere('last_name', 'like', '%'.$a['search'].'%'));
        }

        if (! empty($a['class_name'])) {
            $q->whereHas('enrollments.schoolClass', fn ($c) => $c->where('name', 'like', '%'.$a['class_name'].'%'));
        }

        $students = $q->limit($a['limit'] ?? 15)->get()->map(function ($s) {
            $enrollment = $s->enrollments->last();

            return [
                'name' => $s->first_name.' '.$s->last_name,
                'admission_number' => $enrollment?->admission_number ?? 'N/A',
                'class' => $enrollment?->schoolClass?->name ?? 'N/A',
                'gender' => $s->gender,
                'status' => $s->status,
                'date_of_birth' => $s->date_of_birth?->format('d M Y') ?? null,
                'phone' => $s->phone ?? null,
            ];
        })->toArray();

        return ['students' => $students, 'count' => count($students), 'note' => 'All fields included. Present every column the user asked for.'];
    }

    private function newEnrollments(array $a): array
    {
        $from = $a['from_date'] ?? now()->startOfMonth()->toDateString();
        $to = $a['to_date'] ?? now()->toDateString();

        $rows = Enrollment::with(['student', 'schoolClass'])
            ->whereBetween('admitted_at', [$from, $to])
            ->latest('admitted_at')
            ->limit($a['limit'] ?? 20)
            ->get()
            ->map(fn ($e) => [
                'student' => optional($e->student)->first_name.' '.optional($e->student)->last_name,
                'admission_number' => $e->admission_number ?? 'N/A',
                'class' => $e->schoolClass?->name,
                'admitted_at' => optional($e->admitted_at)->format('d M Y'),
            ])->toArray();

        return ['period' => "{$from} to {$to}", 'count' => count($rows), 'enrollments' => $rows];
    }

    private function academicYears(): array
    {
        $years = AcademicYear::with('terms')->orderByDesc('start_date')->get()->map(fn ($y) => [
            'name' => $y->name,
            'is_current' => (bool) $y->is_current,
            'terms' => $y->terms->map(fn ($t) => [
                'name' => $t->name,
                'is_current' => (bool) $t->is_current,
                'start' => optional($t->start_date)->format('d M Y'),
                'end' => optional($t->end_date)->format('d M Y'),
            ])->toArray(),
        ])->toArray();

        return ['academic_years' => $years, 'count' => count($years)];
    }

    // ─── Exams ──────────────────────────────────────────────────────────────────
    // Results come from the same services as the Results screen, so the assistant and the screens always agree:
    // marks are percentages of the exam's total, positions are per class, pass mark follows the grading scale.

    private function examById(array $a): ?Exam
    {
        return isset($a['exam_id']) ? Exam::find($a['exam_id']) : null;
    }

    /** @return Collection<int, SchoolClass> the classes of an exam, optionally one by name */
    private function examClasses(Exam $exam, array $a)
    {
        $classes = ExamScope::classesFor($exam)->get();
        if (! empty($a['class_name'])) {
            $needle = mb_strtolower($a['class_name']);
            $classes = $classes->filter(fn ($c) => str_contains(mb_strtolower(ExamScope::classLabel($c)), $needle))->values();
        }

        return $classes;
    }

    private function examList(array $a): array
    {
        // Exam has no schoolClass BelongsTo; it has classes() BelongsToMany + all_classes bool
        // Date fields are start_date / end_date, not exam_date
        $q = Exam::with('classes')->latest('start_date');
        if (! empty($a['status']) && $a['status'] !== 'all') {
            $q->where('status', $a['status']);
        }
        if (! empty($a['class_name'])) {
            $q->where(fn ($w) => $w->where('all_classes', true)
                ->orWhereHas('classes', fn ($c) => $c->where('name', 'like', '%'.$a['class_name'].'%')));
        }

        $exams = $q->limit($a['limit'] ?? 10)->get()->map(fn ($e) => [
            'id' => $e->id,
            'name' => $e->name,
            'type' => $e->type,
            'classes' => $e->all_classes ? 'All Classes' : $e->classes->pluck('name')->join(', '),
            'status' => $e->status,
            'out_of' => $e->out_of,
            'marks_deadline' => optional($e->marks_deadline)->format('d M Y'),
            'comments_required_before_publishing' => (bool) $e->require_comments,
            'start_date' => optional($e->start_date)->format('d M Y'),
            'end_date' => optional($e->end_date)->format('d M Y'),
        ])->toArray();

        return ['exams' => $exams, 'count' => count($exams)];
    }

    private function examResultsSummary(array $a): array
    {
        $exam = $this->examById($a);
        if (! $exam) {
            return ['message' => 'No exam found with that id. Use get_exam_list to find the id.'];
        }

        $results = app(ExamResultsService::class);
        $analysis = app(ExamAnalysisService::class);
        $classes = [];
        foreach ($this->examClasses($exam, $a) as $class) {
            $r = $analysis->analyse($exam, $class);
            if ($r['overall']['ranked'] === 0) {
                continue;
            }
            $classes[] = [
                'class' => $r['class']['label'],
                'pupils_with_results' => $r['overall']['ranked'],
                'class_average_percent' => $r['overall']['class_average'],
                'pass_rate_percent' => $r['overall']['pass_rate'],
                'grade_distribution' => $r['overall']['grades'],
                'divisions' => $r['overall']['divisions'],
            ];
        }

        if (! $classes) {
            return ['exam' => $exam->name, 'status' => $exam->status, 'message' => 'No results recorded yet.'];
        }

        $completeness = $results->completeness($exam);

        return [
            'exam' => $exam->name,
            'status' => $exam->status,
            'note' => 'All marks are percentages of the exam total ('.$exam->out_of.'). Pass mark follows the school grading scale.',
            'marks_entered' => $completeness['entered'].' of '.$completeness['expected'],
            'total_students' => array_sum(array_column($classes, 'pupils_with_results')),
            'classes' => $classes,
        ];
    }

    private function topStudents(array $a): array
    {
        $exam = $this->examById($a);
        if (! $exam) {
            return ['message' => 'No exam found with that id. Use get_exam_list to find the id.'];
        }

        $results = app(ExamResultsService::class);
        $rows = collect();
        foreach ($this->examClasses($exam, $a) as $class) {
            $label = ExamScope::classLabel($class);
            foreach ($results->classResults($exam, $class)['rows'] as $row) {
                if ($row['average'] === null) {
                    continue;
                }
                $rows->push([
                    'student' => $row['full_name'],
                    'class' => $label,
                    'position_in_class' => $row['position'],
                    'average_percent' => $row['average'],
                    'grade' => $row['grade'],
                    'division' => $row['division']['label'] ?? null,
                    'subjects_missing' => $row['missing'],
                ]);
            }
        }

        $top = $rows->sortByDesc('average_percent')->take($a['limit'] ?? 10)->values()
            ->map(fn ($r, $i) => ['rank' => $i + 1] + $r)->toArray();

        return ['exam' => $exam->name, 'top_students' => $top, 'count' => count($top)];
    }

    private function subjectAverages(array $a): array
    {
        $exam = $this->examById($a);
        if (! $exam) {
            return ['message' => 'No exam found with that id. Use get_exam_list to find the id.'];
        }

        $results = app(ExamResultsService::class);
        $subjects = [];
        foreach ($this->examClasses($exam, $a) as $class) {
            foreach ($results->classResults($exam, $class)['subjects'] as $s) {
                if ($s['sat'] === 0) {
                    continue;
                }
                $k = $s['name'];
                $subjects[$k]['sat'] = ($subjects[$k]['sat'] ?? 0) + $s['sat'];
                $subjects[$k]['sum'] = ($subjects[$k]['sum'] ?? 0) + $s['average'] * $s['sat'];
                $subjects[$k]['highest'] = max($subjects[$k]['highest'] ?? 0, $s['highest']);
                $subjects[$k]['lowest'] = min($subjects[$k]['lowest'] ?? 100, $s['lowest']);
            }
        }

        $rows = collect($subjects)->map(fn ($v, $name) => [
            'subject' => $name,
            'average_percent' => round($v['sum'] / $v['sat'], 1),
            'highest' => (float) $v['highest'],
            'lowest' => (float) $v['lowest'],
            'students' => (int) $v['sat'],
        ])->sortByDesc('average_percent')->values()->toArray();

        return ['exam' => $exam->name, 'subject_averages' => $rows, 'count' => count($rows)];
    }

    /** Who still owes marks, class by class and subject by subject. */
    private function examProgress(array $a): array
    {
        $exam = $this->examById($a);
        if (! $exam) {
            return ['message' => 'No exam found with that id. Use get_exam_list to find the id.'];
        }

        $grid = app(ExamProgressService::class)->grid($exam);
        $waiting = [];
        foreach ($grid['classes'] as $c) {
            foreach ($c['subjects'] as $s) {
                if (! $s['complete'] && $s['total'] > 0) {
                    $waiting[] = [
                        'class' => $c['label'],
                        'subject' => $s['name'],
                        'entered' => $s['entered'].' of '.$s['total'],
                        'teachers' => collect($s['teachers'])->pluck('name')->join(', ') ?: 'nobody assigned',
                    ];
                }
            }
        }

        return [
            'exam' => $exam->name,
            'status' => $exam->status,
            'marks_entered' => $grid['entered'].' of '.$grid['total'],
            'marks_deadline' => $grid['deadline'],
            'deadline_passed' => $grid['deadline_passed'],
            'waiting_for_marks' => array_slice($waiting, 0, 40),
            'subjects_waiting' => count($waiting),
        ];
    }

    private function examAnalysis(array $a): array
    {
        $exam = $this->examById($a);
        if (! $exam) {
            return ['message' => 'No exam found with that id. Use get_exam_list to find the id.'];
        }
        $class = $this->examClasses($exam, $a)->first();
        if (! $class) {
            return ['message' => 'No class of this exam matches. Use get_exam_list to see which classes sit it.'];
        }

        $r = app(ExamAnalysisService::class)->analyse($exam, $class);

        return [
            'exam' => $exam->name,
            'class' => $r['class']['label'],
            'class_average_percent' => $r['overall']['class_average'],
            'pass_rate_percent' => $r['overall']['pass_rate'],
            'pass_mark_percent' => $r['pass_mark'],
            'grade_distribution' => $r['overall']['grades'],
            'weakest_subjects' => collect($r['subjects'])->filter(fn ($s) => $s['average'] !== null)->sortBy('average')->take(3)->map(fn ($s) => ['subject' => $s['name'], 'average_percent' => $s['average'], 'pass_rate_percent' => $s['pass_rate']])->values()->all(),
            'strongest_subjects' => collect($r['subjects'])->filter(fn ($s) => $s['average'] !== null)->sortByDesc('average')->take(3)->map(fn ($s) => ['subject' => $s['name'], 'average_percent' => $s['average']])->values()->all(),
            'top_pupils' => collect($r['top'])->map(fn ($p) => ['name' => $p['full_name'], 'average_percent' => $p['average'], 'grade' => $p['grade']])->all(),
            'pupils_needing_support' => collect($r['weakest'])->map(fn ($p) => ['name' => $p['full_name'], 'average_percent' => $p['average'], 'grade' => $p['grade']])->all(),
            'class_average_by_exam' => collect($r['trend'])->map(fn ($t) => ['exam' => $t['name'], 'average_percent' => $t['average']])->all(),
        ];
    }

    /** Where the report-card comments stand: class teacher submitted, head approved. */
    private function examCommentsStatus(array $a): array
    {
        $exam = $this->examById($a);
        if (! $exam) {
            return ['message' => 'No exam found with that id. Use get_exam_list to find the id.'];
        }

        $status = app(ExamCommentService::class)->status($exam);

        return [
            'exam' => $exam->name,
            'comments_required_before_publishing' => $status['required'],
            'all_classes_signed_off' => $status['complete'],
            'classes' => collect($status['classes'])->map(fn ($c) => [
                'class' => $c['label'],
                'pupils' => $c['pupils'],
                'class_teacher' => $c['teacher_signed'] ? 'submitted by '.$c['teacher_signed']['by'] : 'waiting ('.$c['teacher_missing'].' comments missing)',
                'head' => $c['head_signed'] ? 'approved by '.$c['head_signed']['by'] : 'waiting ('.$c['head_missing'].' comments missing)',
            ])->all(),
        ];
    }

    private function studentExamHistory(array $a): array
    {
        $student = Student::where('first_name', 'like', '%'.$a['student_name'].'%')
            ->orWhere('last_name', 'like', '%'.$a['student_name'].'%')
            ->first();
        if (! $student) {
            return ['message' => "No student found matching '{$a['student_name']}'."];
        }

        $h = app(ExamAnalysisService::class)->studentHistory($student);

        return [
            'student' => $h['student']['name'],
            'class' => $h['student']['class'],
            'exams' => collect($h['history'])->map(fn ($e) => [
                'exam' => $e['name'], 'term' => $e['term'], 'average_percent' => $e['average'], 'grade' => $e['grade'],
                'position' => $e['position'] ? $e['position'].' of '.$e['class_size'] : null, 'division' => $e['division']['label'] ?? null,
            ])->all(),
        ];
    }

    // ─── Payroll ────────────────────────────────────────────────────────────────

    private function payrollSummary(array $a): array
    {
        $month = $a['month'] ?? now()->format('Y-m');
        [$year, $mon] = explode('-', $month);

        $monthLabel = now()->setYear((int) $year)->setMonth((int) $mon)->format('F Y');

        $q = Payroll::where('year', (int) $year)->where('month', (int) $mon);
        $count = (clone $q)->count();

        if ($count === 0) {
            // Check if ANY payroll data exists at all
            $anyExists = Payroll::count();

            return [
                'month' => $monthLabel,
                'employees_on_payroll' => 0,
                'status' => 'no_data',
                'message' => $anyExists > 0
                    ? "No payroll entries found for {$monthLabel}. Payroll may not have been processed yet for this month."
                    : 'No payroll entries have been recorded in the system yet. Payroll processing has not started.',
            ];
        }

        $basic = (clone $q)->sum('basic_salary_cents') / 100;
        $allowances = (clone $q)->sum('allowances_cents') / 100;
        $deductions = (clone $q)->sum('deductions_cents') / 100;
        $net = (clone $q)->sum('net_salary_cents') / 100;

        return [
            'month' => $monthLabel,
            'employees_on_payroll' => $count,
            'total_basic_salary' => 'TZS '.number_format($basic),
            'total_allowances' => 'TZS '.number_format($allowances),
            'total_deductions' => 'TZS '.number_format($deductions),
            'total_net_salary' => 'TZS '.number_format($net),
            'total_gross_salary' => 'TZS '.number_format($basic + $allowances),
        ];
    }

    private function employeeList(array $a): array
    {
        $q = Employee::query();
        if (! empty($a['department'])) {
            $q->where('department', 'like', '%'.$a['department'].'%');
        }

        $employees = $q->limit($a['limit'] ?? 20)->get()->map(fn ($e) => [
            'name' => $e->full_name,
            'staff_number' => $e->staff_number,
            'role' => $e->role,
            'department' => $e->department,
            'status' => $e->status,
            'email' => $e->email ?? null,
            'phone' => $e->phone ?? null,
        ])->toArray();

        return ['employees' => $employees, 'count' => count($employees)];
    }

    // ─── Suppliers ──────────────────────────────────────────────────────────────

    private function supplierOutstanding(array $a): array
    {
        // SupplierBill open statuses: 'approved' and 'part_paid' (not 'unpaid'/'partial')
        // Use balanceCents (total_cents - paid_cents) for actual amount owed
        $rows = SupplierBill::with('supplier')
            ->whereIn('status', SupplierBill::OPEN)
            ->selectRaw('supplier_id, SUM(total_cents - paid_cents)/100 as balance_owed, SUM(total_cents)/100 as total_billed, COUNT(*) as bill_count')
            ->groupBy('supplier_id')
            ->orderByDesc('balance_owed')
            ->limit($a['limit'] ?? 10)
            ->get()
            ->map(fn ($r) => [
                'supplier' => $r->supplier?->name,
                'balance_owed' => 'TZS '.number_format($r->balance_owed),
                'total_billed' => 'TZS '.number_format($r->total_billed),
                'bill_count' => $r->bill_count,
            ])->toArray();

        return ['outstanding' => $rows, 'count' => count($rows)];
    }

    private function supplierSpend(array $a): array
    {
        $from = $a['from_date'] ?? now()->startOfMonth()->toDateString();
        $to = $a['to_date'] ?? now()->toDateString();

        // Date column is payment_date; supplier is directly on the payment
        $total = SupplierPayment::whereBetween('payment_date', [$from, $to])
            ->where('status', 'approved')
            ->sum('amount_cents') / 100;

        $bySupplier = SupplierPayment::with('supplier')
            ->whereBetween('payment_date', [$from, $to])
            ->where('status', 'approved')
            ->selectRaw('supplier_id, SUM(amount_cents)/100 as total')
            ->groupBy('supplier_id')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($r) => [
                'supplier' => $r->supplier?->name ?? 'Unknown',
                'paid' => 'TZS '.number_format($r->total),
            ])->toArray();

        return [
            'period' => "{$from} to {$to}",
            'total_paid' => 'TZS '.number_format($total),
            'top_suppliers' => $bySupplier,
        ];
    }

    private function recentPurchases(array $a): array
    {
        // GoodsReceipt: date column is receipt_date; no total_cents (use bill total)
        $rows = GoodsReceipt::with(['supplier', 'bill'])
            ->where('status', GoodsReceipt::RECEIVED)
            ->latest('receipt_date')
            ->limit($a['limit'] ?? 10)
            ->get()
            ->map(fn ($r) => [
                'grn_number' => $r->grn_number,
                'supplier' => $r->supplier?->name,
                'notes' => $r->notes,
                'bill_total' => $r->bill ? 'TZS '.number_format($r->bill->total_cents / 100) : null,
                'received_date' => optional($r->receipt_date)->format('d M Y'),
            ])->toArray();

        return ['purchases' => $rows, 'count' => count($rows)];
    }

    // ─── School ─────────────────────────────────────────────────────────────────

    private function schoolOverview(): array
    {
        $school = app()->bound('tenancy.school') ? app('tenancy.school') : null;
        $currentYear = AcademicYear::where('is_current', true)->first();
        $currentTerm = Term::where('is_current', true)->with('academicYear')->first();
        $totalStudents = Enrollment::where('status', 'active')->count();
        $totalClasses = SchoolClass::count();

        return [
            'school_name' => $school?->name ?? 'N/A',
            'active_students' => $totalStudents,
            'total_classes' => $totalClasses,
            'current_academic_year' => $currentYear?->name ?? 'Not set',
            'current_term' => $currentTerm ? "{$currentTerm->name} ({$currentTerm->academicYear?->name})" : 'Not set',
            'term_dates' => $currentTerm
                ? optional($currentTerm->start_date)->format('d M Y').' – '.optional($currentTerm->end_date)->format('d M Y')
                : null,
        ];
    }

    private function classList(array $a): array
    {
        $classes = SchoolClass::orderBy('sort_order')->get()->map(function ($c) use ($a) {
            $enrolledQ = Enrollment::where('school_class_id', $c->id)->where('status', 'active');
            if (! empty($a['academic_year_id'])) {
                $enrolledQ->where('academic_year_id', $a['academic_year_id']);
            }
            $enrolled = $enrolledQ->count();

            return [
                'name' => $c->name,
                'stream' => $c->stream,
                'capacity' => $c->capacity,
                'enrolled' => $enrolled,
                'occupancy' => $c->capacity ? round(($enrolled / $c->capacity) * 100).'%' : 'N/A',
            ];
        })->toArray();

        return ['classes' => $classes, 'total' => count($classes)];
    }

    private function currentTerm(): array
    {
        $term = Term::where('is_current', true)->with('academicYear')->first();
        if (! $term) {
            $term = Term::with('academicYear')->latest('start_date')->first();
        }

        if (! $term) {
            return ['message' => 'No academic term configured yet.'];
        }

        return [
            'term_name' => $term->name,
            'term_number' => $term->number,
            'academic_year' => $term->academicYear?->name,
            'is_current' => $term->is_current,
            'start_date' => optional($term->start_date)->format('d M Y'),
            'end_date' => optional($term->end_date)->format('d M Y'),
            'days_remaining' => $term->end_date ? max(0, now()->diffInDays($term->end_date, false)) : null,
        ];
    }

    private function subjectList(array $a): array
    {
        $q = Subject::active();
        if (! empty($a['class_name'])) {
            $q->whereHas('classes', fn ($c) => $c->where('name', 'like', '%'.$a['class_name'].'%'));
        }

        $subjects = $q->with('classes')->orderBy('name')->get()->map(fn ($s) => [
            'name' => $s->name,
            'code' => $s->code,
            'classes' => $s->classes->pluck('name')->join(', '),
        ])->toArray();

        return ['subjects' => $subjects, 'count' => count($subjects)];
    }

    // ─── Attendance ──────────────────────────────────────────────────────────────
    // Numbers come from AttendanceHistoryService, the same source as the Attendance History page.
    // A late pupil counts as attending, so the rate is (present + late) / records.

    private function classIdByName(?string $name): ?int
    {
        if (! $name) {
            return null;
        }
        $needle = mb_strtolower($name);

        return ExamScope::classes()->get()
            ->first(fn ($c) => str_contains(mb_strtolower(ExamScope::classLabel($c)), $needle))?->id;
    }

    private function attendanceRange(array $a): array
    {
        return AttendanceHistoryService::clampRange($a['from_date'] ?? null, $a['to_date'] ?? null);
    }

    private function attendanceSummary(array $a): array
    {
        [$from, $to] = $this->attendanceRange($a);
        $classId = $this->classIdByName($a['class_name'] ?? null);
        if (! empty($a['class_name']) && ! $classId) {
            return ['message' => "No class found matching '{$a['class_name']}'."];
        }

        $o = app(AttendanceHistoryService::class)->overview($from, $to, $classId);
        $t = $o['totals'];

        return [
            'period' => "{$o['from']} to {$o['to']}",
            'total_records' => $t['records'],
            'present' => $t['present'],
            'absent' => $t['absent'],
            'late' => $t['late'],
            'attendance_rate' => $t['rate'] !== null ? $t['rate'].'%' : 'N/A',
            'by_class' => array_map(fn ($c) => [
                'class' => $c['label'],
                'total' => $c['present'] + $c['late'] + $c['absent'],
                'present' => $c['present'],
                'late' => $c['late'],
                'absent' => $c['absent'],
                'rate' => $c['rate'] !== null ? $c['rate'].'%' : 'N/A',
                'days_without_register' => $c['days_missing'],
            ], $o['classes']),
            'by_date' => count($o['days']) > 1 ? array_map(fn ($d) => [
                'date' => $d['date'], 'present' => $d['present'], 'late' => $d['late'], 'absent' => $d['absent'], 'rate' => $d['rate'].'%',
            ], array_slice($o['days'], 0, 31)) : [],
            'classes_without_register_today' => $o['not_marked'],
        ];
    }

    private function studentAttendance(array $a): array
    {
        $student = Student::where('first_name', 'like', '%'.$a['student_name'].'%')
            ->orWhere('last_name', 'like', '%'.$a['student_name'].'%')
            ->first();

        if (! $student) {
            return ['message' => "No student found matching '{$a['student_name']}'."];
        }

        $q = Attendance::where('student_id', $student->id);
        if (! empty($a['from_date'])) {
            $q->where('date', '>=', $a['from_date']);
        }
        if (! empty($a['to_date'])) {
            $q->where('date', '<=', $a['to_date']);
        }

        $total = (clone $q)->count();
        $present = (clone $q)->where('status', 'present')->count();
        $absent = (clone $q)->where('status', 'absent')->count();
        $late = (clone $q)->where('status', 'late')->count();

        $recentAbsences = (clone $q)->where('status', 'absent')->latest('date')
            ->limit(5)->pluck('date')->map(fn ($d) => $d instanceof Carbon ? $d->format('d M Y') : $d)->toArray();

        return [
            'student' => $student->first_name.' '.$student->last_name,
            'total_days_recorded' => $total,
            'present' => $present,
            'absent' => $absent,
            'late' => $late,
            'attendance_rate' => $total > 0 ? round((($present + $late) / $total) * 100, 1).'%' : 'N/A',
            'recent_absences' => $recentAbsences,
        ];
    }

    /** Who was absent or late on a day. */
    private function attendanceAbsentees(array $a): array
    {
        [$from] = $this->attendanceRange(['from_date' => $a['date'] ?? null, 'to_date' => $a['date'] ?? null]);
        $classId = $this->classIdByName($a['class_name'] ?? null);
        if (! empty($a['class_name']) && ! $classId) {
            return ['message' => "No class found matching '{$a['class_name']}'."];
        }

        $rows = app(AttendanceHistoryService::class)->absentees($from, $classId);

        return [
            'date' => $from->toDateString(),
            'absent' => collect($rows)->where('status', 'absent')->map(fn ($r) => ['name' => $r['name'], 'class' => $r['class'], 'remarks' => $r['remarks']])->values()->all(),
            'late' => collect($rows)->where('status', 'late')->map(fn ($r) => ['name' => $r['name'], 'class' => $r['class']])->values()->all(),
            'message' => $rows === [] ? 'Nobody was marked absent or late (or no register was taken that day).' : null,
        ];
    }

    /** Pupils whose attendance is below a rate, weakest first. */
    private function lowAttendanceStudents(array $a): array
    {
        [$from, $to] = $this->attendanceRange($a);
        $classId = $this->classIdByName($a['class_name'] ?? null);
        if (! empty($a['class_name']) && ! $classId) {
            return ['message' => "No class found matching '{$a['class_name']}'."];
        }
        $threshold = (int) ($a['below_percent'] ?? AttendanceHistoryService::LOW_RATE);

        $r = app(AttendanceHistoryService::class)->pupils($from, $to, $classId);
        $low = collect($r['pupils'])->filter(fn ($p) => $p['rate'] !== null && $p['rate'] < $threshold)->take($a['limit'] ?? 15)->map(fn ($p) => [
            'name' => $p['name'], 'class' => $p['class'], 'days_recorded' => $p['days'], 'absent' => $p['absent'], 'late' => $p['late'], 'attendance_rate' => $p['rate'].'%',
        ])->values()->all();

        return ['period' => "{$r['from']} to {$r['to']}", 'below_percent' => $threshold, 'students' => $low, 'count' => count($low)];
    }

    // ─── Reporting / Deep Finance ────────────────────────────────────────────────

    private function revenueTrend(array $a): array
    {
        $months = max(1, min(24, (int) ($a['months'] ?? 6)));
        $rows = [];

        for ($i = $months - 1; $i >= 0; $i--) {
            $date = now()->subMonths($i);
            $amount = Payment::whereYear('paid_at', $date->year)
                ->whereMonth('paid_at', $date->month)
                ->sum('amount_cents') / 100;

            $rows[] = [
                'month' => $date->format('M Y'),
                'collected' => 'TZS '.number_format($amount),
                'amount_raw' => $amount,
            ];
        }

        $total = array_sum(array_column($rows, 'amount_raw'));
        $avg = $months > 0 ? $total / $months : 0;

        return [
            'period_months' => $months,
            'total_collected' => 'TZS '.number_format($total),
            'monthly_average' => 'TZS '.number_format($avg),
            'trend' => array_map(fn ($r) => ['month' => $r['month'], 'collected' => $r['collected']], $rows),
        ];
    }

    private function budgetSummary(array $a): array
    {
        $year = ! empty($a['academic_year_id'])
            ? AcademicYear::find($a['academic_year_id'])
            : AcademicYear::where('is_current', true)->first();

        if (! $year) {
            return ['message' => 'No active academic year found.'];
        }

        $budget = Budget::where('academic_year_id', $year->id)->whereIn('status', ['active', 'closed'])
            ->with('items')->orderByRaw("status = 'active' desc")->latest()->first();

        if (! $budget) {
            return ['academic_year' => $year->name, 'message' => 'No active budget found for this year.'];
        }

        $sum = app(BudgetActuals::class)->summary($budget);
        $money = fn ($cents) => 'TZS '.number_format($cents / 100);

        // Burn-rate: days elapsed vs days total in the year → project full-year spend
        $yearStart = $year->start_date ? Carbon::parse($year->start_date) : null;
        $yearEnd = $year->end_date ? Carbon::parse($year->end_date) : null;
        $today = now();
        $daysTotal = ($yearStart && $yearEnd) ? max(1, $yearStart->diffInDays($yearEnd)) : null;
        $daysElapsed = ($yearStart && $today->gt($yearStart)) ? min($daysTotal ?? 999, $yearStart->diffInDays($today)) : null;
        $daysRemaining = ($yearEnd && $today->lt($yearEnd)) ? $today->diffInDays($yearEnd) : 0;
        $yearProgress = ($daysTotal && $daysElapsed !== null) ? round($daysElapsed / $daysTotal * 100, 1) : null;

        // Daily burn rate and projection
        $dailyBurn = ($daysElapsed && $daysElapsed > 0) ? $sum['actual_cents'] / $daysElapsed : null;
        $projectedSpend = ($dailyBurn && $daysTotal) ? (int) ($dailyBurn * $daysTotal) : null;
        $projectedVariance = $projectedSpend !== null ? $projectedSpend - $sum['planned_cents'] : null;

        $lines = array_map(fn ($l) => [
            'category' => $l['category'] ?: 'General',
            'planned' => $money($l['planned_cents']),
            'actual' => $money($l['actual_cents']),
            'remaining' => $money(max(0, $l['remaining_cents'])),
            'used' => $l['percent'].'%',
            'over_budget' => $l['over'] ? 'YES ⚠' : 'No',
            'overspend_amount' => $l['over'] ? $money($l['actual_cents'] - $l['planned_cents']) : null,
        ], $sum['lines']);

        $result = [
            'academic_year' => $year->name,
            'budget_name' => $budget->name,
            'status' => $budget->status,
            'year_progress' => $yearProgress !== null ? $yearProgress.'% of year elapsed' : 'N/A',
            'days_remaining_in_year' => $daysRemaining > 0 ? $daysRemaining.' days' : 'Year ended',
            'total_planned' => $money($sum['planned_cents']),
            'total_actual_spent' => $money($sum['actual_cents']),
            'total_remaining' => $money(max(0, $sum['planned_cents'] - $sum['actual_cents'])),
            'utilisation' => $sum['planned_cents'] > 0 ? round($sum['actual_cents'] / $sum['planned_cents'] * 100, 1).'%' : 'N/A',
            'variance' => $money(abs($sum['planned_cents'] - $sum['actual_cents'])).' '.($sum['actual_cents'] > $sum['planned_cents'] ? 'OVER budget' : 'under budget'),
            'lines_over_budget' => $sum['over_count'],
            'categories_over_budget' => array_values(array_map(
                fn ($l) => $l['category'] ?: 'General',
                array_filter($sum['lines'], fn ($l) => $l['over'])
            )),
        ];

        if ($projectedSpend !== null) {
            $result['projected_full_year_spend'] = $money($projectedSpend);
            $result['projected_variance'] = $money(abs($projectedVariance)).' '.($projectedVariance > 0 ? 'OVER budget (projected)' : 'under budget (projected)');
            $result['daily_burn_rate'] = $money((int) $dailyBurn).'/day';
        }

        $result['by_category'] = $lines;

        return $result;
    }

    private function budgetForecast(array $a): array
    {
        $actuals = app(BudgetActuals::class);
        $money = fn ($cents) => 'TZS '.number_format($cents / 100);

        // Load all historical closed/active budgets ordered oldest → newest
        $budgets = Budget::with(['items', 'academicYear'])
            ->whereIn('status', ['active', 'closed'])
            ->whereHas('academicYear')
            ->get()
            ->sortBy(fn ($b) => $b->academicYear?->start_date)
            ->values();

        if ($budgets->count() < 1) {
            return ['message' => 'No budget history found. Create and close at least one budget to enable forecasting.'];
        }

        // Collect per-category actuals across all years
        $categoryHistory = [];
        $yearLabels = [];

        foreach ($budgets as $budget) {
            $label = $budget->academicYear->name;
            $yearLabels[] = $label;
            $sum = $actuals->summary($budget);

            foreach ($sum['lines'] as $line) {
                $cat = $line['category'] ?: 'General';
                if (! isset($categoryHistory[$cat])) {
                    $categoryHistory[$cat] = [];
                }
                $categoryHistory[$cat][$label] = [
                    'planned_cents' => $line['planned_cents'],
                    'actual_cents' => $line['actual_cents'],
                ];
            }
        }

        // For each category compute: average actual, growth rate, and recommended forecast
        $forecastLines = [];
        foreach ($categoryHistory as $cat => $yearData) {
            $actuals_list = array_values(array_column($yearData, 'actual_cents'));
            $planned_list = array_values(array_column($yearData, 'planned_cents'));
            $n = count($actuals_list);

            $avgActual = $n > 0 ? array_sum($actuals_list) / $n : 0;
            $avgPlanned = $n > 0 ? array_sum($planned_list) / $n : 0;

            // Year-over-year growth rate (if ≥2 years of data)
            $growthRate = null;
            if ($n >= 2) {
                $first = $actuals_list[0];
                $last = $actuals_list[$n - 1];
                $growthRate = $first > 0 ? round((($last - $first) / $first) * 100, 1) : null;
            }

            // Forecast = last actual × (1 + avg annual growth), floor at avg actual
            $lastActual = $actuals_list[$n - 1] ?? 0;
            $annualGrowth = ($n >= 2 && $growthRate !== null) ? $growthRate / max(1, $n - 1) / 100 : 0.05;
            $annualGrowth = max(-0.5, min(0.5, $annualGrowth)); // cap between -50% and +50%
            $forecast = (int) ($lastActual > 0 ? $lastActual * (1 + $annualGrowth) : $avgActual * 1.05);

            // Confidence: high if 3+ years, medium if 2, low if 1
            $confidence = $n >= 3 ? 'High' : ($n === 2 ? 'Medium' : 'Low — only 1 year of data');

            $forecastLines[] = [
                'category' => $cat,
                'years_of_data' => $n,
                'average_actual_spend' => $money((int) $avgActual),
                'average_planned_budget' => $money((int) $avgPlanned),
                'last_year_actual' => $money($lastActual),
                'yoy_growth_rate' => $growthRate !== null ? $growthRate.'%' : 'N/A',
                'recommended_budget' => $money($forecast),
                'confidence' => $confidence,
            ];
        }

        // Sort by recommended budget descending
        usort($forecastLines, fn ($a, $b) => $b['recommended_budget'] <=> $a['recommended_budget']);

        $totalForecast = array_sum(array_map(fn ($l) => (int) str_replace(['TZS ', ','], '', $l['recommended_budget']), $forecastLines));
        $lastBudget = $budgets->last();
        $lastSum = $actuals->summary($lastBudget);

        return [
            'based_on_years' => implode(', ', $yearLabels),
            'years_analysed' => $budgets->count(),
            'last_year_total_actual' => $money($lastSum['actual_cents']),
            'recommended_total_next_budget' => $money($totalForecast),
            'forecast_method' => 'Year-over-year growth trend per category, capped at ±50% per year',
            'note' => 'Categories with only 1 year of data use a conservative +5% growth assumption.',
            'forecast_by_category' => $forecastLines,
        ];
    }

    private function budgetHistory(array $a): array
    {
        $actuals = app(BudgetActuals::class);
        $money = fn ($cents) => 'TZS '.number_format($cents / 100);

        $budgets = Budget::with(['items', 'academicYear'])
            ->whereIn('status', ['active', 'closed'])
            ->whereHas('academicYear')
            ->get()
            ->sortBy(fn ($b) => $b->academicYear?->start_date)
            ->values();

        if ($budgets->isEmpty()) {
            return ['message' => 'No budget history found.'];
        }

        $history = $budgets->map(function ($budget) use ($actuals, $money) {
            $sum = $actuals->summary($budget);
            $utilisation = $sum['planned_cents'] > 0
                ? round($sum['actual_cents'] / $sum['planned_cents'] * 100, 1)
                : 0;

            return [
                'academic_year' => $budget->academicYear->name,
                'budget_name' => $budget->name,
                'status' => $budget->status,
                'total_planned' => $money($sum['planned_cents']),
                'total_actual' => $money($sum['actual_cents']),
                'utilisation' => $utilisation.'%',
                'over_budget' => $sum['over_count'] > 0 ? 'Yes ('.$sum['over_count'].' categories)' : 'No',
                'variance' => $money(abs($sum['planned_cents'] - $sum['actual_cents']))
                    .' '.($sum['actual_cents'] > $sum['planned_cents'] ? 'over' : 'under'),
            ];
        })->toArray();

        // Trend insight: is spending growing or shrinking?
        $actuals_trend = array_column($history, 'total_actual');
        $trend = count($history) >= 2 ? (end($actuals_trend) > reset($actuals_trend) ? 'increasing' : 'decreasing') : 'insufficient data';

        return [
            'years_on_record' => $budgets->count(),
            'spending_trend' => $trend,
            'history' => $history,
        ];
    }

    private function discountSummary(array $a): array
    {
        $q = Discount::with('student');
        if (! empty($a['academic_year_id'])) {
            $q->whereHas('invoice', fn ($i) => $i->where('academic_year_id', $a['academic_year_id']));
        }

        $total = (clone $q)->count();
        $totalAmount = (clone $q)->get()->sum(fn ($d) => $d->amount_cents->cents()) / 100;

        $byType = (clone $q)->get()->groupBy('type')->map(fn ($group, $type) => [
            'type' => $type ?: 'general',
            'count' => $group->count(),
            'total' => 'TZS '.number_format($group->sum(fn ($d) => $d->amount_cents->cents()) / 100),
        ])->values()->toArray();

        return [
            'total_discounts' => $total,
            'total_amount_discounted' => 'TZS '.number_format($totalAmount),
            'by_type' => $byType,
        ];
    }

    private function refundSummary(array $a): array
    {
        $q = Refund::query();
        if (! empty($a['from_date'])) {
            $q->where('refunded_at', '>=', $a['from_date']);
        }
        if (! empty($a['to_date'])) {
            $q->where('refunded_at', '<=', $a['to_date'].' 23:59:59');
        }

        $total = (clone $q)->count();
        $totalAmount = (clone $q)->get()->sum(fn ($r) => $r->amount_cents->cents()) / 100;

        $recent = (clone $q)->with('student')->latest('refunded_at')->limit(10)->get()->map(fn ($r) => [
            'student' => optional($r->student)->first_name.' '.optional($r->student)->last_name,
            'amount' => 'TZS '.number_format($r->amount_cents->cents() / 100),
            'reason' => $r->reason,
            'date' => optional($r->refunded_at)->format('d M Y'),
        ])->toArray();

        return [
            'total_refunds' => $total,
            'total_amount_refunded' => 'TZS '.number_format($totalAmount),
            'recent_refunds' => $recent,
        ];
    }

    private function studentFinancialSummary(array $a): array
    {
        $name = $a['student_name'];
        $students = Student::where(fn ($q) => $q
            ->where('first_name', 'like', '%'.$name.'%')
            ->orWhere('last_name', 'like', '%'.$name.'%')
        )->limit(5)->get();

        if ($students->isEmpty()) {
            return ['message' => "No student found matching '{$name}'."];
        }

        return ['students' => $students->map(function ($s) {
            $invoices = Invoice::where('student_id', $s->id)->with('payments')->get();
            $totalInvoiced = $invoices->sum(fn ($i) => $i->total_amount_cents->cents()
                + $i->arrears_cents->cents()
                - $i->discount_cents->cents()) / 100;
            $totalPaid = $invoices->sum(fn ($i) => $i->paidCents()) / 100;
            $balance = max(0, $totalInvoiced - $totalPaid);

            return [
                'name' => $s->first_name.' '.$s->last_name,
                'total_invoiced' => 'TZS '.number_format($totalInvoiced),
                'total_paid' => 'TZS '.number_format($totalPaid),
                'outstanding_balance' => 'TZS '.number_format($balance),
                'payment_status' => $balance <= 0 ? 'Fully Paid' : ($totalPaid > 0 ? 'Partial' : 'Unpaid'),
                'invoices_count' => $invoices->count(),
            ];
        })->toArray(), 'count' => $students->count()];
    }

    private function guardianList(array $a): array
    {
        $q = Guardian::with('students');
        if (! empty($a['student_name'])) {
            $q->whereHas('students', fn ($s) => $s
                ->where('first_name', 'like', '%'.$a['student_name'].'%')
                ->orWhere('last_name', 'like', '%'.$a['student_name'].'%'));
        }

        $guardians = $q->limit($a['limit'] ?? 15)->get()->map(fn ($g) => [
            'name' => $g->first_name.' '.$g->last_name,
            'phone' => $g->phone,
            'email' => $g->email,
            'students' => $g->students->map(fn ($s) => $s->first_name.' '.$s->last_name)->join(', '),
            'relation' => $g->students->first()?->pivot?->relation,
        ])->toArray();

        return ['guardians' => $guardians, 'count' => count($guardians)];
    }

    // ─── Super Admin — Schools & Subscriptions ───────────────────────────────────

    private function allSchools(array $a): array
    {
        $q = School::with('subscription')->where('is_provisioned', true);

        if (! empty($a['status'])) {
            $q->whereHas('subscription', fn ($s) => $s->where('status', $a['status']));
        }
        if (! empty($a['plan'])) {
            $q->whereHas('subscription', fn ($s) => $s->where('plan', $a['plan']));
        }

        $schools = $q->orderBy('name')->get()->map(function ($s) {
            $sub = $s->subscription;
            $daysLeft = $sub?->daysLeft();

            return [
                'name' => $s->name,
                'level' => $s->level?->value ?? 'N/A',
                'region' => $s->region,
                'plan' => $sub?->plan ?? 'none',
                'status' => $sub?->status ?? 'no subscription',
                'days_remaining' => $daysLeft !== null ? $daysLeft.' days' : 'N/A',
                'expires_at' => optional($sub?->periodEndsAt())->format('d M Y') ?? 'N/A',
                'is_active' => $sub?->isActive() ? 'Yes' : 'No',
            ];
        })->toArray();

        return ['schools' => $schools, 'total' => count($schools)];
    }

    private function schoolDetail(array $a): array
    {
        $school = School::with(['subscription', 'subscription.payments'])
            ->where('name', 'like', '%'.$a['school_name'].'%')
            ->first();

        if (! $school) {
            return ['error' => 'School not found: '.$a['school_name']];
        }

        $sub = $school->subscription;
        $payments = SubscriptionPayment::where('school_id', $school->id)
            ->orderByDesc('created_at')->limit(10)->get()
            ->map(fn ($p) => [
                'date' => optional($p->created_at)->format('d M Y'),
                'plan' => $p->plan,
                'months' => $p->months,
                'amount' => number_format($p->amount_cents / 100).' '.$p->currency,
                'period' => optional($p->period_starts_at)->format('d M Y').' – '.optional($p->period_ends_at)->format('d M Y'),
                'reference' => $p->payment_reference,
            ])->toArray();

        return [
            'school' => [
                'name' => $school->name,
                'code' => $school->code,
                'level' => $school->level?->value ?? 'N/A',
                'region' => $school->region,
                'district' => $school->district,
                'phone' => $school->phone,
                'email' => $school->email,
                'owner' => $school->owner_name,
                'is_active' => $school->is_active ? 'Yes' : 'No',
                'established' => $school->established_year,
            ],
            'subscription' => $sub ? [
                'plan' => $sub->plan,
                'status' => $sub->status,
                'days_remaining' => $sub->daysLeft() !== null ? $sub->daysLeft().' days' : 'N/A',
                'expires_at' => optional($sub->periodEndsAt())->format('d M Y'),
                'starts_at' => optional($sub->starts_at)->format('d M Y'),
                'trial_ends_at' => optional($sub->trial_ends_at)->format('d M Y'),
                'amount' => $sub->amount_cents ? number_format($sub->amount_cents / 100).' '.($sub->currency ?? 'TZS') : 'N/A',
                'is_active' => $sub->isActive() ? 'Yes' : 'No',
                'in_intro_offer' => $sub->inIntroOffer() ? 'Yes' : 'No',
            ] : ['status' => 'No subscription record'],
            'payment_history' => $payments,
            'total_payments' => count($payments),
        ];
    }

    private function subscriptionOverview(): array
    {
        $byStatus = Subscription::selectRaw('status, count(*) as count')
            ->groupBy('status')->pluck('count', 'status')->toArray();

        $byPlan = Subscription::selectRaw('plan, count(*) as count')
            ->groupBy('plan')->pluck('count', 'plan')->toArray();

        $totalRevenueCents = SubscriptionPayment::sum('amount_cents');
        $revenueThisMonth = SubscriptionPayment::whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)->sum('amount_cents');

        $activeCount = ($byStatus['active'] ?? 0) + ($byStatus['trial'] ?? 0) + ($byStatus['grace'] ?? 0);
        $expiredCount = ($byStatus['expired'] ?? 0) + ($byStatus['suspended'] ?? 0);
        $expiringIn7 = Subscription::expiringWithinDays(7)->count();
        $expiringIn30 = Subscription::expiringWithinDays(30)->count();

        return [
            'total_schools' => School::where('is_provisioned', true)->count(),
            'active_subscriptions' => $activeCount,
            'expired_or_suspended' => $expiredCount,
            'by_status' => $byStatus,
            'by_plan' => $byPlan,
            'expiring_within_7_days' => $expiringIn7,
            'expiring_within_30_days' => $expiringIn30,
            'total_revenue_all_time' => 'TZS '.number_format($totalRevenueCents / 100),
            'revenue_this_month' => 'TZS '.number_format($revenueThisMonth / 100),
        ];
    }

    private function expiringSubscriptions(array $a): array
    {
        $days = (int) ($a['days'] ?? 30);

        $subs = Subscription::with('school')
            ->expiringWithinDays($days)
            ->whereHas('school', fn ($q) => $q->whereNotNull('name')->where('name', '!=', ''))
            ->get()
            ->map(fn ($s) => [
                'school' => $s->school->name,
                'plan' => $s->plan,
                'status' => $s->status,
                'expires_at' => optional($s->periodEndsAt())->format('d M Y'),
                'days_left' => $s->daysLeft(),
                'phone' => $s->school->phone ?? null,
                'email' => $s->school->email ?? null,
            ])
            ->sortBy('days_left')
            ->values()
            ->toArray();

        return [
            'expiring_within_days' => $days,
            'count' => count($subs),
            'schools' => $subs,
        ];
    }

    private function expiredSubscriptions(): array
    {
        $subs = Subscription::with('school')
            ->whereIn('status', ['expired', 'suspended'])
            ->whereHas('school', fn ($q) => $q->whereNotNull('name')->where('name', '!=', ''))
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn ($s) => [
                'school' => $s->school->name,
                'plan' => $s->plan,
                'status' => $s->status,
                'expired_at' => optional($s->periodEndsAt())->format('d M Y'),
                'phone' => $s->school->phone ?? null,
                'email' => $s->school->email ?? null,
            ])->toArray();

        return ['count' => count($subs), 'schools' => $subs];
    }

    private function subscriptionPayments(array $a): array
    {
        $months = (int) ($a['months'] ?? 6);
        $q = SubscriptionPayment::with('school')
            ->where('created_at', '>=', now()->subMonths($months))
            ->orderByDesc('created_at');

        if (! empty($a['school_name'])) {
            $q->whereHas('school', fn ($s) => $s->where('name', 'like', '%'.$a['school_name'].'%'));
        }

        $payments = $q->get()->map(fn ($p) => [
            'date' => optional($p->created_at)->format('d M Y'),
            'school' => $p->school?->name ?? 'N/A',
            'plan' => $p->plan,
            'months' => $p->months,
            'amount' => number_format($p->amount_cents / 100).' '.($p->currency ?? 'TZS'),
            'period' => optional($p->period_starts_at)->format('d M Y').' – '.optional($p->period_ends_at)->format('d M Y'),
            'reference' => $p->payment_reference,
        ])->toArray();

        $total = array_sum(array_column(
            SubscriptionPayment::where('created_at', '>=', now()->subMonths($months))->get()->toArray(),
            'amount_cents'
        ));

        return [
            'period' => "Last {$months} months",
            'total_collected' => 'TZS '.number_format($total / 100),
            'payment_count' => count($payments),
            'payments' => $payments,
        ];
    }

    private function trialSchools(): array
    {
        $subs = Subscription::with('school')
            ->where('status', 'trial')
            ->whereHas('school', fn ($q) => $q->whereNotNull('name')->where('name', '!=', ''))
            ->orderBy('trial_ends_at')
            ->get()
            ->map(fn ($s) => [
                'school' => $s->school->name,
                'trial_ends_at' => optional($s->trial_ends_at)->format('d M Y'),
                'days_left' => $s->daysLeft(),
                'is_expired' => $s->trial_ends_at && now()->isAfter($s->trial_ends_at) ? 'Yes' : 'No',
                'phone' => $s->school->phone ?? null,
                'email' => $s->school->email ?? null,
            ])->toArray();

        return ['trial_schools' => $subs, 'count' => count($subs)];
    }

    private function subscriptionRevenueTrend(array $a): array
    {
        $months = (int) ($a['months'] ?? 12);

        $rows = SubscriptionPayment::selectRaw("DATE_FORMAT(created_at, '%Y-%m') as month, SUM(amount_cents) as total_cents, COUNT(*) as payments")
            ->where('created_at', '>=', now()->subMonths($months))
            ->groupByRaw("DATE_FORMAT(created_at, '%Y-%m')")
            ->orderBy('month')
            ->get()
            ->map(fn ($r) => [
                'month' => $r->month,
                'revenue' => 'TZS '.number_format($r->total_cents / 100),
                'payments' => $r->payments,
            ])->toArray();

        return ['months' => $months, 'trend' => $rows];
    }
}
