<?php

namespace App\Console\Commands;

use App\Models\AcademicYear;
use App\Models\Budget;
use App\Models\BudgetItem;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Refund;
use App\Models\School;
use App\Services\Budget\BudgetActuals;
use App\Services\TenancyManager;
use App\Support\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Presentation data for Budget vs Actual: an active budget for the school's current academic year with a line for
 * every expense category the school spends on, planned a little above, close to or below what was really spent, so the
 * page shows healthy lines, one near its limit and one over budget; plus a refunds line and a hand-typed line.
 *
 * Run with:  php artisan budget:seed-demo <school-slug>
 * Safe to run twice: the budget is matched by name and its lines by category.
 */
class SeedBudgetDemo extends Command
{
    protected $signature = 'budget:seed-demo {school : the school slug}';

    protected $description = 'Add a realistic active budget (planned vs real spending) to a school, for demos';

    /** planned = real spending x this, in turn: comfortable, near the limit, over, comfortable, comfortable... */
    private const SHAPE = [1.45, 1.12, 0.88, 1.7, 1.3, 1.08, 2.1, 1.55, 1.2];

    public function handle(): int
    {
        $school = School::where('slug', $this->argument('school'))->first();
        if (! $school) {
            $this->error('School not found');

            return self::FAILURE;
        }
        if ($school->is_provisioned) {
            app(TenancyManager::class)->initialize($school);
        } else {
            app()->instance('active_school', $school);
        }

        $year = AcademicYear::where('is_current', true)->first()
            ?? AcademicYear::whereDate('start_date', '<=', now())->whereDate('end_date', '>=', now())->first()
            ?? AcademicYear::latest('start_date')->first();
        if (! $year) {
            $this->error('The school has no academic year yet');

            return self::FAILURE;
        }

        $own = fn (array $a) => Tenant::stripSchoolId($a + ['school_id' => $school->id]);
        $budget = Budget::firstOrCreate(
            ['academic_year_id' => $year->id, 'name' => 'Budget '.$year->name],
            $own(['status' => 'active']),
        );
        if ($budget->status === 'draft') {
            $budget->update(['status' => 'active']);
        }

        $from = $year->start_date;
        $to = $year->end_date;
        $round = fn (float $cents) => (int) (ceil($cents / 100 / 100_000) * 100_000 * 100);   // up to the next 100,000 TZS

        $spent = Expense::where('status', 'approved')->whereDate('expense_date', '>=', $from)->whereDate('expense_date', '<=', $to)
            ->selectRaw('category_id, SUM(amount_cents) AS cents')->groupBy('category_id')->orderByDesc('cents')->pluck('cents', 'category_id');
        $names = ExpenseCategory::whereIn('id', $spent->keys())->pluck('name', 'id');

        $made = 0;
        $i = 0;
        foreach ($spent as $categoryId => $cents) {
            $planned = max(100_000_00, $round((float) $cents * self::SHAPE[$i % count(self::SHAPE)]));
            $i++;
            $item = BudgetItem::firstOrNew(['budget_id' => $budget->id, 'expense_category_id' => $categoryId]);
            if (! $item->exists) {
                $made++;
            }
            $item->fill([
                'category' => $names[$categoryId] ?? 'Other', 'description' => ($names[$categoryId] ?? 'Other').' for the year',
                'planned_cents' => $planned, 'actual_cents' => 0, 'kind' => 'expense',
            ])->save();
        }

        // refunds paid to parents, and a line typed by hand (staff welfare is not an expense category here)
        $refunds = (int) Refund::whereDate('refunded_at', '>=', $from)->whereDate('refunded_at', '<=', $to)->sum('amount_cents');
        $refundLine = BudgetItem::firstOrNew(['budget_id' => $budget->id, 'kind' => 'refunds']);
        $made += $refundLine->exists ? 0 : 1;
        $refundLine->fill(['category' => 'Refunds', 'description' => 'Fee refunds to parents', 'planned_cents' => max(50_000_000, $round($refunds * 2.5)), 'actual_cents' => 0, 'expense_category_id' => null])->save();

        $manual = BudgetItem::firstOrNew(['budget_id' => $budget->id, 'category' => 'Staff welfare', 'kind' => 'expense', 'expense_category_id' => null]);
        $made += $manual->exists ? 0 : 1;
        $manual->fill(['description' => 'Staff tea, events and welfare (tracked by hand)', 'planned_cents' => 120_000_000, 'actual_cents' => 45_000_000])->save();

        $sum = app(BudgetActuals::class)->summary($budget->fresh('items'));
        $this->info("school: {$school->name} · {$budget->name} ({$year->name}) · lines added: {$made}");
        foreach ($sum['lines'] as $l) {
            $this->line(sprintf('  %-28s planned %12s  actual %12s  %3d%%  %s', mb_substr($l['category'], 0, 28), number_format($l['planned_cents'] / 100), number_format($l['actual_cents'] / 100), $l['percent'], $l['over'] ? 'OVER' : ''));
        }
        $this->info(sprintf('total planned %s · spent %s · lines over budget %d', number_format($sum['planned_cents'] / 100), number_format($sum['actual_cents'] / 100), $sum['over_count']));

        DB::disconnect();

        return self::SUCCESS;
    }
}
