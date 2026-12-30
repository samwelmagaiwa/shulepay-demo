<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exam module — per-school tenant database.
 *
 * The original tenant schema modelled an exam as belonging to ONE class
 * (exams.school_class_id, exam_date). Real exams (a term's mid-term, terminal
 * test...) run across every class, with results held per student and subject,
 * so an exam is now class-independent: school_class_id becomes nullable and the
 * columns the central schema already has are added here, giving both schemas the
 * same shape for the same Eloquent models.
 *
 * Tenant tables carry no school_id — the whole database is one school.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            if (! Schema::hasColumn('subjects', 'is_active')) {
                $table->boolean('is_active')->default(true);
            }
        });

        Schema::table('exams', function (Blueprint $table) {
            if (! Schema::hasColumn('exams', 'academic_year_id')) {
                $table->foreignId('academic_year_id')->nullable()->constrained()->nullOnDelete();
            }
            if (! Schema::hasColumn('exams', 'type')) {
                $table->string('type', 50)->default('terminal');
            }
            if (! Schema::hasColumn('exams', 'start_date')) {
                $table->date('start_date')->nullable();
            }
            if (! Schema::hasColumn('exams', 'end_date')) {
                $table->date('end_date')->nullable();
            }
            if (! Schema::hasColumn('exams', 'status')) {
                $table->string('status', 20)->default('draft');
            }
            if (! Schema::hasColumn('exams', 'published_at')) {
                $table->timestamp('published_at')->nullable();
            }
            if (! Schema::hasColumn('exams', 'published_by')) {
                $table->unsignedBigInteger('published_by')->nullable();
            }
            if (! Schema::hasColumn('exams', 'grading_snapshot')) {
                // Grading scale frozen at publish so published report cards never shift.
                $table->json('grading_snapshot')->nullable();
            }
            if (! Schema::hasColumn('exams', 'created_by')) {
                $table->unsignedBigInteger('created_by')->nullable();
            }
        });

        // An exam no longer belongs to a single class. Re-declared nullable; the
        // existing foreign key is kept.
        Schema::table('exams', function (Blueprint $table) {
            $table->unsignedBigInteger('school_class_id')->nullable()->change();
        });

        Schema::table('exam_results', function (Blueprint $table) {
            if (! Schema::hasColumn('exam_results', 'remarks')) {
                $table->text('remarks')->nullable();
            }
            if (! Schema::hasColumn('exam_results', 'is_absent')) {
                $table->boolean('is_absent')->default(false);
            }
            if (! Schema::hasColumn('exam_results', 'entered_by')) {
                $table->unsignedBigInteger('entered_by')->nullable();
            }
        });

        if (! Schema::hasTable('grading_scales')) {
            Schema::create('grading_scales', function (Blueprint $table) {
                $table->id();
                $table->string('grade', 5);
                // Lower bound only: a band runs up to the next band's lower bound,
                // so bands can never overlap or leave a gap.
                $table->decimal('min_marks', 5, 2);
                $table->unsignedTinyInteger('points')->nullable();
                $table->string('remark', 100)->nullable();
                $table->timestamps();

                $table->unique('grade');
                $table->unique('min_marks');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('grading_scales');

        Schema::table('exam_results', function (Blueprint $table) {
            foreach (['remarks', 'is_absent', 'entered_by'] as $column) {
                if (Schema::hasColumn('exam_results', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('exams', function (Blueprint $table) {
            if (Schema::hasColumn('exams', 'academic_year_id')) {
                $table->dropConstrainedForeignId('academic_year_id');
            }
            foreach (['type', 'start_date', 'end_date', 'status', 'published_at', 'published_by', 'created_by', 'grading_snapshot'] as $column) {
                if (Schema::hasColumn('exams', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('subjects', function (Blueprint $table) {
            if (Schema::hasColumn('subjects', 'is_active')) {
                $table->dropColumn('is_active');
            }
        });
    }
};
