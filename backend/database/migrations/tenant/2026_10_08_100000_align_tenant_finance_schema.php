<?php

// The tenant finance tables were created with a different shape from the central
// ones the models and controllers are written against — every write to them from a
// provisioned school returned a 500 (unknown column / no default for a legacy
// NOT NULL column). Same approach as the guardians / fee_structures / transport
// alignments: purely additive, legacy columns are kept (made nullable where they
// have no default and nothing writes them any more) and their data is copied across.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function add(string $table, string $column, callable $define): void
    {
        if (Schema::hasTable($table) && ! Schema::hasColumn($table, $column)) {
            Schema::table($table, fn (Blueprint $t) => $define($t));
        }
    }

    private function relax(string $table, string $column, callable $define): void
    {
        if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
            Schema::table($table, fn (Blueprint $t) => $define($t));
        }
    }

    private function copy(string $table, string $from, string $to): void
    {
        if (Schema::hasTable($table) && Schema::hasColumn($table, $from) && Schema::hasColumn($table, $to)) {
            DB::table($table)->whereNull($to)->whereNotNull($from)->update([$to => DB::raw("`{$from}`")]);
        }
    }

    public function up(): void
    {
        // invoice_lines — registering a new student / generating an invoice from a fee
        // structure that has items writes the fee item each line came from.
        $this->add('invoice_lines', 'fee_item_id', fn ($t) => $t->unsignedBigInteger('fee_item_id')->nullable()->after('invoice_id'));

        // payment_promises
        $this->add('payment_promises', 'guardian_id', fn ($t) => $t->unsignedBigInteger('guardian_id')->nullable());
        $this->add('payment_promises', 'recorded_by', fn ($t) => $t->unsignedBigInteger('recorded_by')->nullable());
        $this->add('payment_promises', 'promised_date', fn ($t) => $t->date('promised_date')->nullable());
        $this->add('payment_promises', 'notes', fn ($t) => $t->text('notes')->nullable());
        $this->add('payment_promises', 'reminder_sent_day_before', fn ($t) => $t->boolean('reminder_sent_day_before')->default(false));
        $this->add('payment_promises', 'reminder_sent_on_day', fn ($t) => $t->boolean('reminder_sent_on_day')->default(false));
        $this->relax('payment_promises', 'promised_at', fn ($t) => $t->date('promised_at')->nullable()->change());
        $this->copy('payment_promises', 'promised_at', 'promised_date');
        $this->copy('payment_promises', 'note', 'notes');

        // discounts
        $this->add('discounts', 'percentage', fn ($t) => $t->decimal('percentage', 5, 2)->default(0));
        $this->add('discounts', 'is_percentage', fn ($t) => $t->boolean('is_percentage')->default(false));
        $this->add('discounts', 'applied_by', fn ($t) => $t->unsignedBigInteger('applied_by')->nullable());
        $this->add('discounts', 'applied_at', fn ($t) => $t->timestamp('applied_at')->nullable());
        $this->copy('discounts', 'approved_by', 'applied_by');

        // installment_plans — the models treat each row as ONE installment of a plan;
        // the tenant table described the plan as a single header row.
        $this->add('installment_plans', 'student_id', fn ($t) => $t->unsignedBigInteger('student_id')->nullable());
        $this->add('installment_plans', 'installment_number', fn ($t) => $t->unsignedTinyInteger('installment_number')->nullable());
        $this->add('installment_plans', 'due_date', fn ($t) => $t->date('due_date')->nullable());
        $this->add('installment_plans', 'amount_cents', fn ($t) => $t->unsignedBigInteger('amount_cents')->nullable());
        $this->add('installment_plans', 'paid_amount_cents', fn ($t) => $t->unsignedBigInteger('paid_amount_cents')->default(0));
        $this->relax('installment_plans', 'installments', fn ($t) => $t->unsignedTinyInteger('installments')->nullable()->change());
        $this->relax('installment_plans', 'amount_per_installment_cents', fn ($t) => $t->unsignedBigInteger('amount_per_installment_cents')->nullable()->change());
        $this->relax('installment_plans', 'first_due_date', fn ($t) => $t->date('first_due_date')->nullable()->change());

        // refunds
        $this->add('refunds', 'payment_id', fn ($t) => $t->unsignedBigInteger('payment_id')->nullable());

        // sms_logs — SmsService / SmsController write sender_id, recipient_phone,
        // student_id and sent_at; the tenant table had recipient / provider / reference.
        $this->add('sms_logs', 'sender_id', fn ($t) => $t->unsignedBigInteger('sender_id')->nullable());
        $this->add('sms_logs', 'recipient_phone', fn ($t) => $t->string('recipient_phone', 20)->nullable());
        $this->add('sms_logs', 'student_id', fn ($t) => $t->unsignedBigInteger('student_id')->nullable());
        $this->add('sms_logs', 'sent_at', fn ($t) => $t->timestamp('sent_at')->nullable());
        $this->relax('sms_logs', 'recipient', fn ($t) => $t->string('recipient', 20)->nullable()->change());
        $this->copy('sms_logs', 'recipient', 'recipient_phone');

        // petty_cash_entries — the model uses top_up / expense and keeps a running balance.
        $this->add('petty_cash_entries', 'balance_after_cents', fn ($t) => $t->bigInteger('balance_after_cents')->default(0));
        if (Schema::hasTable('petty_cash_entries') && Schema::hasColumn('petty_cash_entries', 'type')) {
            DB::statement("ALTER TABLE `petty_cash_entries` MODIFY `type` ENUM('in','out','top_up','expense') NOT NULL");
            DB::table('petty_cash_entries')->where('type', 'in')->update(['type' => 'top_up']);
            DB::table('petty_cash_entries')->where('type', 'out')->update(['type' => 'expense']);
            DB::statement("ALTER TABLE `petty_cash_entries` MODIFY `type` ENUM('top_up','expense') NOT NULL");
        }

        // supplier_payments
        $this->add('supplier_payments', 'payment_date', fn ($t) => $t->date('payment_date')->nullable());
        $this->add('supplier_payments', 'notes', fn ($t) => $t->text('notes')->nullable());
        $this->relax('supplier_payments', 'paid_at', fn ($t) => $t->date('paid_at')->nullable()->change());
        $this->relax('supplier_payments', 'description', fn ($t) => $t->string('description')->nullable()->change());
        $this->copy('supplier_payments', 'paid_at', 'payment_date');

        // suppliers.balance_cents is what the school owes a supplier; paying more than is
        // owed (an advance) makes it negative, which an UNSIGNED column cannot hold.
        $this->relax('suppliers', 'balance_cents', fn ($t) => $t->bigInteger('balance_cents')->default(0)->change());

        // budgets / budget_items
        $this->add('budgets', 'name', fn ($t) => $t->string('name')->nullable());
        $this->relax('budgets', 'title', fn ($t) => $t->string('title')->nullable()->change());
        $this->copy('budgets', 'title', 'name');
        $this->add('budget_items', 'planned_cents', fn ($t) => $t->bigInteger('planned_cents')->default(0));
        $this->add('budget_items', 'actual_cents', fn ($t) => $t->bigInteger('actual_cents')->default(0));
        $this->relax('budget_items', 'amount_cents', fn ($t) => $t->unsignedBigInteger('amount_cents')->default(0)->change());
        if (Schema::hasTable('budget_items') && Schema::hasColumn('budget_items', 'amount_cents')) {
            DB::table('budget_items')->where('planned_cents', 0)->where('amount_cents', '>', 0)->update(['planned_cents' => DB::raw('`amount_cents`')]);
        }
    }

    public function down(): void
    {
        // Additive data-alignment migration — nothing to reverse.
    }
};
