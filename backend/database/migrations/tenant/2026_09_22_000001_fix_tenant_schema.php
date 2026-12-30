<?php

// Corrective migration: aligns the tenant DB schema with the central DB models.
// The original tenant migration used different column names and was missing columns.
// Tables with no production data are dropped and recreated; others are altered.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ── 1. terms: add missing `number` column ─────────────────────────────
        if (! Schema::hasColumn('terms', 'number')) {
            Schema::table('terms', function (Blueprint $table) {
                $table->unsignedTinyInteger('number')->default(1)->after('name');
            });
        }

        // ── 2. payments: add deleted_at, notes; rename reference/received_by ──
        Schema::table('payments', function (Blueprint $table) {
            if (! Schema::hasColumn('payments', 'deleted_at')) {
                $table->softDeletes();
            }
            if (! Schema::hasColumn('payments', 'notes')) {
                $table->text('notes')->nullable();
            }
            // Rename reference → reference_number (model uses reference_number)
            if (Schema::hasColumn('payments', 'reference') && ! Schema::hasColumn('payments', 'reference_number')) {
                $table->renameColumn('reference', 'reference_number');
            }
            // Rename received_by → recorded_by (model uses recorded_by)
            if (Schema::hasColumn('payments', 'received_by') && ! Schema::hasColumn('payments', 'recorded_by')) {
                $table->renameColumn('received_by', 'recorded_by');
            }
        });

        // ── 3. refunds: add student_id, refunded_by, refunded_at ──────────────
        Schema::table('refunds', function (Blueprint $table) {
            if (! Schema::hasColumn('refunds', 'student_id')) {
                $table->unsignedBigInteger('student_id')->nullable()->after('id');
                $table->foreign('student_id')->references('id')->on('students')->nullOnDelete();
            }
            if (! Schema::hasColumn('refunds', 'refunded_by')) {
                $table->unsignedBigInteger('refunded_by')->nullable();
                $table->foreign('refunded_by')->references('id')->on('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('refunds', 'refunded_at')) {
                $table->timestamp('refunded_at')->nullable();
            }
        });

        // ── 4. primary_fee_categories: rename name→category, add amount_cents ─
        Schema::table('primary_fee_categories', function (Blueprint $table) {
            if (Schema::hasColumn('primary_fee_categories', 'name') && ! Schema::hasColumn('primary_fee_categories', 'category')) {
                $table->renameColumn('name', 'category');
            }
            if (! Schema::hasColumn('primary_fee_categories', 'amount_cents')) {
                $table->unsignedBigInteger('amount_cents')->default(0);
            }
        });

        // ── 5. stationary_requests: drop and recreate with correct schema ─────
        Schema::dropIfExists('stationary_requests');
        Schema::create('stationary_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('inventory_items')->nullOnDelete();
            $table->string('item_name');
            $table->decimal('quantity_requested', 8, 2);
            $table->decimal('quantity_provided', 8, 2)->nullable();
            $table->string('unit')->default('pcs');
            $table->text('reason')->nullable();
            $table->enum('status', ['pending', 'approved', 'provided', 'rejected'])->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('provided_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        // ── 6. inventory_transactions: drop and recreate ──────────────────────
        Schema::dropIfExists('inventory_transactions');
        Schema::create('inventory_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->string('type', 20)->default('in'); // in | out | adjustment | issue_out
            $table->decimal('quantity', 10, 2);
            $table->text('notes')->nullable();
            $table->string('reference')->nullable();
            $table->string('issued_to')->nullable();
            $table->date('transaction_date');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // ── 7. inventory_items: add missing columns ───────────────────────────
        Schema::table('inventory_items', function (Blueprint $table) {
            if (! Schema::hasColumn('inventory_items', 'type')) {
                $table->string('type', 20)->default('consumable')->after('id');
            }
            if (! Schema::hasColumn('inventory_items', 'is_active')) {
                $table->boolean('is_active')->default(true);
            }
            if (! Schema::hasColumn('inventory_items', 'deleted_at')) {
                $table->softDeletes();
            }
            // category_id FK may not exist — add nullable category string instead
            if (! Schema::hasColumn('inventory_items', 'category')) {
                $table->string('category')->nullable();
            }
            if (! Schema::hasColumn('inventory_items', 'unit_cost_cents')) {
                $table->unsignedBigInteger('unit_cost_cents')->default(0);
            }
        });
    }

    public function down(): void
    {
        // Reverse only safe operations
        Schema::table('terms', function (Blueprint $table) {
            if (Schema::hasColumn('terms', 'number')) {
                $table->dropColumn('number');
            }
        });

        Schema::table('payments', function (Blueprint $table) {
            if (Schema::hasColumn('payments', 'deleted_at')) {
                $table->dropSoftDeletes();
            }
        });
    }
};
