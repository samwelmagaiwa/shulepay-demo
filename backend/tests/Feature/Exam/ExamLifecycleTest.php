<?php

namespace Tests\Feature\Exam;

use App\Models\AcademicYear;
use App\Models\Exam;
use App\Models\GradingScale;
use App\Models\SchoolNotification;
use App\Models\Term;

class ExamLifecycleTest extends ExamTestCase
{
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Term 1 Mid-term',
            'type' => 'midterm',
            'term_id' => $this->term->id,
            'start_date' => '2026-03-02',
            'end_date' => '2026-03-06',
        ];
    }

    /** A fully-marked, open exam ready to publish. */
    private function readyExam(): Exam
    {
        $this->assignSubjects();
        $exam = $this->makeExam();
        $this->seedMarks($exam, [
            'ali' => ['math' => 90, 'english' => 80],
            'baraka' => ['math' => 70, 'english' => 'absent'],
            'chausiku' => ['math' => 55, 'english' => 65],
        ]);

        return $exam;
    }

    // ── creating ─────────────────────────────────────────────────────────────

    public function test_a_manager_creates_a_draft_exam_tied_to_the_terms_year(): void
    {
        $response = $this->actingAsRole('academic_pri')->postJson('/api/exams', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.term', 'Muhula 1')
            ->assertJsonPath('data.academic_year', '2026');

        $exam = Exam::find($response->json('data.id'));
        $this->assertSame($this->year->id, $exam->academic_year_id);
        $this->assertSame($this->school->id, $exam->school_id);
        $this->assertNotNull($exam->created_by);
    }

    public function test_teachers_accountants_and_parents_cannot_create_exams(): void
    {
        foreach (['teacher_pri', 'teacher_sec', 'accountant'] as $role) {
            $this->actingAsRole($role)->postJson('/api/exams', $this->payload())->assertForbidden();
        }

        $this->actingAsUser($this->makeParent($this->students['ali']))->postJson('/api/exams', $this->payload())->assertForbidden();
        $this->assertSame(0, Exam::count());
    }

    public function test_required_fields_are_reported_in_plain_language(): void
    {
        $this->actingAsRole('head_teacher')->postJson('/api/exams', [])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors([
                'name' => 'Enter the exam name (for example "Term 1 Mid-term").',
                'type' => 'Choose the exam type.',
                'term_id' => 'Choose the term this exam belongs to.',
            ]);
    }

    public function test_an_unknown_type_and_reversed_dates_are_rejected(): void
    {
        $this->actingAsRole('head_teacher')
            ->postJson('/api/exams', $this->payload(['type' => 'pop-quiz', 'start_date' => '2026-03-10', 'end_date' => '2026-03-01']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'type' => 'The exam type must be one of: test, midterm, terminal, annual, mock.',
                'end_date' => 'The end date cannot be before the start date.',
            ]);
    }

    public function test_an_exam_name_is_unique_within_a_term_only(): void
    {
        $this->makeExam(Exam::STATUS_DRAFT);
        $secondTerm = Term::create(['academic_year_id' => $this->year->id, 'name' => 'Muhula 2', 'number' => 2, 'start_date' => '2026-05-01', 'end_date' => '2026-08-31']);

        $this->actingAsRole('head_teacher');
        $this->postJson('/api/exams', $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => 'An exam with this name already exists in the selected term.']);

        $this->postJson('/api/exams', $this->payload(['term_id' => $secondTerm->id]))->assertCreated();
    }

    public function test_a_term_from_another_school_is_refused(): void
    {
        $foreignYear = AcademicYear::where('school_id', $this->otherSchool->id)->firstOrFail();
        $foreignTerm = Term::create(['academic_year_id' => $foreignYear->id, 'name' => 'Term 1', 'number' => 1, 'start_date' => '2026-01-01', 'end_date' => '2026-04-30']);

        $this->actingAsRole('head_teacher')->postJson('/api/exams', $this->payload(['term_id' => $foreignTerm->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['term_id' => 'The selected term does not exist.']);
    }

    // ── reading ──────────────────────────────────────────────────────────────

    public function test_the_list_can_be_filtered_and_only_shows_this_schools_exams(): void
    {
        $this->makeExam(Exam::STATUS_DRAFT, ['name' => 'Draft one']);
        $this->makeExam(Exam::STATUS_OPEN, ['name' => 'Open one']);
        Exam::create(['school_id' => $this->otherSchool->id, 'academic_year_id' => AcademicYear::where('school_id', $this->otherSchool->id)->value('id'),
            'term_id' => Term::create(['academic_year_id' => AcademicYear::where('school_id', $this->otherSchool->id)->value('id'), 'name' => 'T', 'number' => 1, 'start_date' => '2026-01-01', 'end_date' => '2026-02-01'])->id,
            'name' => 'Foreign exam', 'type' => 'test', 'status' => 'open']);

        $this->actingAsRole('teacher_pri');
        $this->assertSame(['Open one', 'Draft one'], collect($this->getJson('/api/exams')->assertOk()->json('data'))->pluck('name')->all());
        $this->assertSame(['Open one'], collect($this->getJson('/api/exams?status=open')->json('data'))->pluck('name')->all());
        $this->assertSame(['Draft one'], collect($this->getJson('/api/exams?search=draft')->json('data'))->pluck('name')->all());

        $this->getJson('/api/exams?status=bogus')->assertUnprocessable();
    }

    public function test_showing_an_exam_reports_completeness_and_whether_it_can_publish(): void
    {
        $exam = $this->readyExam();

        $this->actingAsRole('head_teacher')->getJson("/api/exams/{$exam->id}")
            ->assertOk()
            ->assertJsonPath('completeness.expected', 6)
            ->assertJsonPath('completeness.entered', 6)
            ->assertJsonPath('completeness.missing', 0)
            ->assertJsonPath('can_publish', true);
    }

    public function test_another_schools_exam_is_not_found(): void
    {
        $foreign = Exam::withoutGlobalScopes()->create([
            'school_id' => $this->otherSchool->id, 'academic_year_id' => $this->year->id, 'term_id' => $this->term->id,
            'name' => 'Foreign', 'type' => 'test', 'status' => 'open',
        ]);

        $this->actingAsRole('head_teacher');
        $this->getJson("/api/exams/{$foreign->id}")->assertNotFound();
        $this->postJson("/api/exams/{$foreign->id}/publish")->assertNotFound();
        $this->deleteJson("/api/exams/{$foreign->id}")->assertNotFound();
    }

    // ── workflow ─────────────────────────────────────────────────────────────

    public function test_opening_a_draft_exam_seeds_the_grading_scale(): void
    {
        $this->assignSubjects();
        $exam = $this->makeExam(Exam::STATUS_DRAFT);
        $this->assertSame(0, GradingScale::count());

        $this->actingAsRole('academic_pri')->postJson("/api/exams/{$exam->id}/open")
            ->assertOk()
            ->assertJsonPath('data.status', 'open');

        $this->assertGreaterThan(0, GradingScale::count());
    }

    public function test_an_exam_cannot_be_opened_twice_or_opened_once_published(): void
    {
        $this->actingAsRole('head_teacher');

        $this->postJson('/api/exams/'.$this->makeExam(Exam::STATUS_OPEN)->id.'/open')
            ->assertStatus(409)->assertJsonPath('message', 'This exam is already open for marks entry.');

        $this->postJson('/api/exams/'.$this->makeExam(Exam::STATUS_PUBLISHED, ['name' => 'Done'])->id.'/open')
            ->assertStatus(409)->assertJsonPath('message', 'This exam is already published.');
    }

    public function test_a_draft_exam_cannot_be_published(): void
    {
        $exam = $this->makeExam(Exam::STATUS_DRAFT);

        $this->actingAsRole('head_teacher')->postJson("/api/exams/{$exam->id}/publish")
            ->assertStatus(409)
            ->assertJsonPath('code', 'EXAM_NOT_OPEN');
    }

    public function test_publishing_with_no_classes_ready_is_refused(): void
    {
        $exam = $this->makeExam();

        $this->actingAsRole('head_teacher')->postJson("/api/exams/{$exam->id}/publish")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'EXAM_NO_CLASSES');
    }

    public function test_publishing_with_no_marks_is_refused(): void
    {
        $this->assignSubjects();
        $exam = $this->makeExam();

        $this->actingAsRole('head_teacher')->postJson("/api/exams/{$exam->id}/publish")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'EXAM_EMPTY');
    }

    public function test_publishing_incomplete_marks_says_how_many_are_missing_and_where(): void
    {
        $this->assignSubjects();
        $exam = $this->makeExam();
        $this->seedMarks($exam, ['ali' => ['math' => 90, 'english' => 80], 'baraka' => ['math' => 70]]);

        $this->actingAsRole('head_teacher')->postJson("/api/exams/{$exam->id}/publish")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'EXAM_INCOMPLETE')
            ->assertJsonPath('details.missing', 3)
            ->assertJsonPath('details.by_class.0.class', 'Darasa la 5')
            ->assertJsonPath('details.by_class.0.missing', 3);

        $this->assertSame('open', $exam->fresh()->status);
    }

    public function test_a_head_teacher_publishes_complete_results_and_staff_are_notified(): void
    {
        $exam = $this->readyExam();

        $this->actingAsRole('head_teacher')->postJson("/api/exams/{$exam->id}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        $exam->refresh();
        $this->assertNotNull($exam->published_at);
        $this->assertNotNull($exam->published_by);
        $this->assertCount(5, $exam->grading_snapshot, 'the scale is frozen onto the exam');

        $notice = SchoolNotification::where('type', 'exam_published')->firstOrFail();
        $this->assertSame('all', $notice->recipient_role, 'staff-visible: parents have no notification inbox');
        $this->assertSame($this->school->id, $notice->school_id);
        $this->assertStringContainsString('Term 1 Mid-term', $notice->title);
    }

    public function test_stored_grades_are_refreshed_when_publishing(): void
    {
        $exam = $this->readyExam();
        $this->actingAsRole('head_teacher')->getJson('/api/grading-scale');
        $exam->results()->update(['grade' => 'X']);

        $this->actingAsRole('head_teacher')->postJson("/api/exams/{$exam->id}/publish")->assertOk();

        $this->assertSame('A', $exam->results()->where('marks', 90)->value('grade'));
        $this->assertSame('C', $exam->results()->where('marks', 55)->value('grade'));
    }

    public function test_only_school_leadership_can_publish(): void
    {
        $exam = $this->readyExam();

        foreach (['teacher_pri', 'teacher_sec', 'accountant', 'parent'] as $role) {
            $this->actingAsRole($role)->postJson("/api/exams/{$exam->id}/publish")->assertForbidden();
        }
        $this->assertSame('open', $exam->fresh()->status);

        // Heads, the owner and the academic coordinators may publish.
        $this->actingAsRole('academic_sec')->postJson("/api/exams/{$exam->id}/publish")->assertOk();
    }

    public function test_publishing_twice_is_refused(): void
    {
        $exam = $this->readyExam();
        $this->actingAsRole('headmaster')->postJson("/api/exams/{$exam->id}/publish")->assertOk();

        $this->postJson("/api/exams/{$exam->id}/publish")->assertStatus(409)->assertJsonPath('message', 'This exam is already published.');
    }

    public function test_a_published_exam_is_locked_against_edits_and_deletion(): void
    {
        $exam = $this->readyExam();
        $this->actingAsRole('head_teacher')->postJson("/api/exams/{$exam->id}/publish")->assertOk();

        $this->putJson("/api/exams/{$exam->id}", $this->payload(['name' => 'Renamed']))
            ->assertStatus(409)->assertJsonPath('code', 'EXAM_PUBLISHED');
        $this->deleteJson("/api/exams/{$exam->id}")->assertStatus(409)->assertJsonPath('code', 'EXAM_PUBLISHED');

        $this->assertSame('Term 1 Mid-term', $exam->fresh()->name);
    }

    public function test_unpublishing_reopens_the_exam_and_clears_the_frozen_scale(): void
    {
        $exam = $this->readyExam();
        $this->actingAsRole('head_teacher');
        $this->postJson("/api/exams/{$exam->id}/publish")->assertOk();

        // a reason is required, and goes into the audit log
        $this->postJson("/api/exams/{$exam->id}/unpublish")->assertUnprocessable();
        $this->postJson("/api/exams/{$exam->id}/unpublish", ['reason' => 'A wrong mark was found'])->assertOk()->assertJsonPath('data.status', 'open');

        $exam->refresh();
        $this->assertNull($exam->published_at);
        $this->assertNull($exam->grading_snapshot);
        $this->postJson("/api/exams/{$exam->id}/unpublish", ['reason' => 'A wrong mark was found'])->assertStatus(409);
    }

    public function test_an_unpublished_exam_can_be_edited_and_deleted_by_a_manager(): void
    {
        $exam = $this->makeExam(Exam::STATUS_DRAFT);

        $this->actingAsRole('academic_pri')->putJson("/api/exams/{$exam->id}", $this->payload(['name' => 'Renamed']))
            ->assertOk()->assertJsonPath('data.name', 'Renamed');

        $this->deleteJson("/api/exams/{$exam->id}")->assertOk();
        $this->assertNull(Exam::find($exam->id));
    }

    public function test_deleting_an_exam_removes_its_marks(): void
    {
        $this->assignSubjects();
        $exam = $this->makeExam();
        $this->seedMarks($exam, ['ali' => ['math' => 50]]);

        $this->actingAsRole('head_teacher')->deleteJson("/api/exams/{$exam->id}")->assertOk();

        $this->assertDatabaseCount('exam_results', 0);
    }
}
