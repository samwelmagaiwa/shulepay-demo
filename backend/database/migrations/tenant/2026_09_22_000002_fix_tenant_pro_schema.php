<?php

// Corrective migration: aligns pro-feature tenant tables with central DB models.
// All tables were created by the original tenant migration with different column
// names or missing columns. Tables with no production data are dropped and
// recreated; others are altered in place.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ── 0. enrollments: rename enrolled_at→admitted_at, add missing columns ─
        Schema::table('enrollments', function (Blueprint $table) {
            if (Schema::hasColumn('enrollments', 'enrolled_at') && ! Schema::hasColumn('enrollments', 'admitted_at')) {
                $table->renameColumn('enrolled_at', 'admitted_at');
            }
            if (! Schema::hasColumn('enrollments', 'term_id')) {
                $table->unsignedBigInteger('term_id')->nullable()->after('academic_year_id');
                $table->foreign('term_id')->references('id')->on('terms')->nullOnDelete();
            }
            if (! Schema::hasColumn('enrollments', 'previous_school')) {
                $table->string('previous_school', 200)->nullable();
            }
        });

        // ── 1. expense_categories: add missing `type` column ──────────────────
        if (! Schema::hasColumn('expense_categories', 'type')) {
            Schema::table('expense_categories', function (Blueprint $table) {
                $table->string('type')->default('operational')->after('name');
            });
        }

        // ── 2. expenses: rename spent_at→expense_date, add missing columns ────
        Schema::table('expenses', function (Blueprint $table) {
            // Rename FK column: expense_category_id → category_id (model uses category_id)
            if (Schema::hasColumn('expenses', 'expense_category_id') && ! Schema::hasColumn('expenses', 'category_id')) {
                $table->renameColumn('expense_category_id', 'category_id');
            }
            // Rename spent_at → expense_date (model uses expense_date)
            if (Schema::hasColumn('expenses', 'spent_at') && ! Schema::hasColumn('expenses', 'expense_date')) {
                $table->renameColumn('spent_at', 'expense_date');
            }
            // Add status (required for Expense::where('status','approved') in reports)
            if (! Schema::hasColumn('expenses', 'status')) {
                $table->string('status')->default('approved')->after('amount_cents');
            }
            // Add other model columns
            if (! Schema::hasColumn('expenses', 'vendor')) {
                $table->string('vendor')->nullable();
            }
            if (! Schema::hasColumn('expenses', 'receipt_reference')) {
                $table->string('receipt_reference')->nullable();
            }
            if (! Schema::hasColumn('expenses', 'approved_by')) {
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->foreign('approved_by')->references('id')->on('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('expenses', 'approved_at')) {
                $table->timestamp('approved_at')->nullable();
            }
            if (! Schema::hasColumn('expenses', 'notes')) {
                $table->text('notes')->nullable();
            }
            if (! Schema::hasColumn('expenses', 'deleted_at')) {
                $table->softDeletes();
            }
        });

        // ── 3. employees: drop and recreate with model-aligned schema ─────────
        // Original tenant schema used completely different column names.
        // No real data yet (pro features were 500ing), so drop is safe.
        Schema::dropIfExists('payroll_entries'); // has FK on employees
        Schema::dropIfExists('assets');          // has FK on employees (custodian_employee_id)
        Schema::dropIfExists('employees');
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->string('staff_number')->unique();
            $table->string('full_name');
            $table->string('role');
            $table->string('department')->nullable();
            $table->unsignedBigInteger('basic_salary_cents')->default(0);
            $table->date('hire_date')->nullable();
            $table->string('status')->default('active'); // active | on_leave | terminated
            $table->softDeletes();
            $table->timestamps();

            $table->index('status');
        });

        // ── 4. payroll_entries: recreate with model-aligned schema ────────────
        Schema::create('payroll_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->tinyInteger('month');         // 1-12
            $table->smallInteger('year');
            $table->unsignedBigInteger('basic_salary_cents')->default(0);
            $table->unsignedBigInteger('allowances_cents')->default(0);
            $table->unsignedBigInteger('deductions_cents')->default(0);
            $table->unsignedBigInteger('net_salary_cents')->default(0);
            $table->string('payment_method')->nullable(); // cash | bank | mpesa
            $table->date('payment_date')->nullable();
            $table->string('status')->default('pending'); // pending | paid
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->foreign('recorded_by')->references('id')->on('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['month', 'year']);
            $table->index('status');
        });

        // ── 5. suppliers: add missing columns ─────────────────────────────────
        Schema::table('suppliers', function (Blueprint $table) {
            if (! Schema::hasColumn('suppliers', 'contact_name')) {
                $table->string('contact_name')->nullable()->after('name');
            }
            if (! Schema::hasColumn('suppliers', 'balance_cents')) {
                $table->unsignedBigInteger('balance_cents')->default(0);
            }
            if (! Schema::hasColumn('suppliers', 'deleted_at')) {
                $table->softDeletes();
            }
        });

        // ── 6. assets: recreate with model-aligned schema (dropped above with employees) ──
        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->string('asset_tag')->nullable()->unique();
            $table->string('name');
            $table->string('category')->nullable();
            $table->string('location')->nullable();
            $table->date('purchase_date')->nullable();
            $table->unsignedBigInteger('cost_cents')->default(0);
            $table->unsignedBigInteger('purchase_cost_cents')->default(0);
            $table->unsignedBigInteger('current_value_cents')->default(0);
            $table->string('condition')->default('good');
            $table->string('status')->default('in_use');
            $table->boolean('is_active')->default(true);
            $table->string('serial_number')->nullable();
            $table->text('notes')->nullable();
            $table->string('supplier_name')->nullable();
            $table->string('invoice_no')->nullable();
            $table->string('funding_source')->nullable();
            $table->string('depreciation_method')->nullable();
            $table->unsignedSmallInteger('useful_life_years')->nullable();
            $table->decimal('depreciation_rate', 5, 2)->nullable();
            $table->unsignedBigInteger('salvage_value_cents')->default(0);
            $table->string('custodian')->nullable();
            $table->foreignId('custodian_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->unsignedBigInteger('registered_by')->nullable();
            $table->foreign('registered_by')->references('id')->on('users')->nullOnDelete();
            $table->timestamp('registered_at')->nullable();
            $table->timestamp('disposed_at')->nullable();
            $table->unsignedBigInteger('disposed_by')->nullable();
            $table->foreign('disposed_by')->references('id')->on('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Safe rollbacks only
        Schema::table('expense_categories', function (Blueprint $table) {
            if (Schema::hasColumn('expense_categories', 'type')) {
                $table->dropColumn('type');
            }
        });
    }
};
