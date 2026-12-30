<?php

namespace Tests\Feature\Exam;

use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamResult;
use App\Models\Subject;

class MarksEntryTest extends ExamTestCase
{
    private Exam $exam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assignSubjects();
        $this->exam = $this->makeExam();
    }

    private function body(array $entries, ?Subject $subject = null): array
    {
        return [
            'school_class_id' => $this->class->id,
            'subject_id' => ($subject ?? $this->math)->id,
            'entries' => $entries,
        ];
    }

    private function entry(string $student, mixed $marks = null, array $extra = []): array
    {
        return ['student_id' => $this->students[$student]->id, 'marks' => $marks] + $extra;
    }

    private function save(array $entries, ?Subject $subject = null)
    {
        return $this->putJson("/api/exams/{$this->exam->id}/marks", $this->body($entries, $subject));
    }

    private function gridUrl(?Subject $subject = null): string
    {
        return "/api/exams/{$this->exam->id}/marks?school_class_id={$this->class->id}&subject_id=".($subject ?? $this->math)->id;
    }

    // ── the grid ─────────────────────────────────────────────────────────────

    public function test_the_grid_lists_the_roster_alphabetically_with_blank_marks(): void
    {
        $response = $this->actingAsRole('teacher_pri')->getJson($this->gridUrl())->assertOk();

        $this->assertSame(['Ali Juma', 'Baraka Said', 'Chausiku Omari'], collect($response->json('data.students'))->pluck('full_name')->all());
        $response->assertJsonPath('data.subject.name', 'Mathematics')
            ->assertJsonPath('data.editable', true)
            ->assertJsonPath('data.students.0.marks', null)
            ->assertJsonPath('data.progress.total', 3)
            ->assertJsonPath('data.progress.entered', 0);
    }

    public function test_the_grid_only_lists_active_enrolled_pupils_of_that_class(): void
    {
        Enrollment::where('student_id', $this->students['baraka']->id)->update(['status' => 'transferred']);
        $this->students['chausiku']->delete();

        $names = collect($this->actingAsRole('teacher_pri')->getJson($this->gridUrl())->json('data.students'))->pluck('full_name');

        $this->assertSame(['Ali Juma'], $names->all());
    }

    public function test_the_grid_needs_a_class_and_a_subject(): void
    {
        $this->actingAsRole('teacher_pri')->getJson("/api/exams/{$this->exam->id}/marks")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['school_class_id' => 'Choose a class.', 'subject_id' => 'Choose a subject.']);
    }

    public function test_the_grid_refuses_a_subject_the_class_does_not_sit(): void
    {
        $science = Subject::create(['school_id' => $this->school->id, 'name' => 'Science']);

        $this->actingAsRole('teacher_pri')->getJson($this->gridUrl($science))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'SUBJECT_NOT_IN_CLASS')
            ->assertJsonPath('message', 'Science is not taught in Darasa la 5. Assign the subject to the class first.');
    }

    // ── saving ───────────────────────────────────────────────────────────────

    public function test_a_teacher_saves_marks_and_grades_are_worked_out(): void
    {
        $this->actingAsRole('teacher_pri');

        $this->save([$this->entry('ali', 85), $this->entry('baraka', 62.5), $this->entry('chausiku', 15)])
            ->assertOk()
            ->assertJsonPath('saved', 3)
            ->assertJsonPath('message', '3 mark(s) saved for Mathematics.')
            ->assertJsonPath('data.progress.entered', 3);

        $grades = ExamResult::where('subject_id', $this->math->id)->pluck('grade', 'student_id');
        $this->assertSame('A', $grades[$this->students['ali']->id]);
        $this->assertSame('B', $grades[$this->students['baraka']->id]);
        $this->assertSame('E', $grades[$this->students['chausiku']->id]);
        $this->assertEquals(62.5, ExamResult::where('student_id', $this->students['baraka']->id)->value('marks'));
    }

    public function test_the_response_returns_the_refreshed_grid(): void
    {
        $this->actingAsRole('teacher_pri');

        $grid = $this->save([$this->entry('ali', 85)])->json('data.students');

        $this->assertSame(85, $grid[0]['marks']);
        $this->assertSame('A', $grid[0]['grade']);
    }

    public function test_saving_the_same_grid_twice_updates_rather_than_duplicates(): void
    {
        $this->actingAsRole('teacher_pri');

        $this->save([$this->entry('ali', 50)])->assertOk();
        $this->save([$this->entry('ali', 90)])->assertOk();

        $this->assertSame(1, ExamResult::count());
        $this->assertEquals(90, ExamResult::first()->marks);
        $this->assertSame('A', ExamResult::first()->grade);
    }

    public function test_a_blank_entry_clears_a_mistaken_mark(): void
    {
        $this->actingAsRole('teacher_pri');
        $this->save([$this->entry('ali', 50)])->assertOk();

        $this->save([$this->entry('ali', null)])
            ->assertOk()
            ->assertJsonPath('cleared', 1)
            ->assertJsonPath('message', '1 cleared for Mathematics.');

        $this->assertSame(0, ExamResult::count());
    }

    public function test_absence_is_recorded_without_marks_or_grade(): void
    {
        $this->actingAsRole('teacher_pri');

        $this->save([$this->entry('ali', null, ['absent' => true])])->assertOk()->assertJsonPath('data.progress.entered', 1);

        $result = ExamResult::firstOrFail();
        $this->assertTrue($result->is_absent);
        $this->assertNull($result->marks);
        $this->assertNull($result->grade);
    }

    public function test_marking_absent_discards_marks_that_were_previously_entered(): void
    {
        $this->actingAsRole('teacher_pri');
        $this->save([$this->entry('ali', 70)])->assertOk();

        $this->save([$this->entry('ali', null, ['absent' => true])])->assertOk();

        $this->assertNull(ExamResult::firstOrFail()->marks);
    }

    public function test_a_remark_can_be_kept_without_a_mark(): void
    {
        $this->actingAsRole('teacher_pri');

        $this->save([$this->entry('ali', null, ['remarks' => '  Sick, retake  '])])->assertOk();

        $this->assertSame('Sick, retake', ExamResult::firstOrFail()->remarks);
    }

    public function test_zero_is_a_real_mark_not_a_blank(): void
    {
        $this->actingAsRole('teacher_pri');

        $this->save([$this->entry('ali', 0)])->assertOk()->assertJsonPath('saved', 1);

        $this->assertNotNull(ExamResult::first()->marks);
        $this->assertSame('E', ExamResult::first()->grade);
    }

    public function test_marks_for_different_subjects_are_kept_apart(): void
    {
        $this->actingAsRole('teacher_pri');
        $this->save([$this->entry('ali', 90)], $this->math)->assertOk();
        $this->save([$this->entry('ali', 40)], $this->english)->assertOk();

        $this->assertSame(2, ExamResult::count());
        $this->assertEquals(40, ExamResult::where('subject_id', $this->english->id)->value('marks'));
    }

    // ── validation ───────────────────────────────────────────────────────────

    public function test_out_of_range_and_non_numeric_marks_name_the_row(): void
    {
        $this->actingAsRole('teacher_pri');

        $this->save([$this->entry('ali', 50), $this->entry('baraka', 101), $this->entry('chausiku', 'abc')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'entries.1.marks' => 'Row 2: marks cannot be more than 100.',
                'entries.2.marks' => 'Row 3: marks must be a number.',
            ]);

        $this->assertSame(0, ExamResult::count(), 'a failed batch saves nothing');
    }

    public function test_negative_marks_and_too_many_decimals_are_refused(): void
    {
        $this->actingAsRole('teacher_pri');

        $this->save([$this->entry('ali', -1), $this->entry('baraka', 50.123)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'entries.0.marks' => 'Row 1: marks cannot be negative.',
                'entries.1.marks' => 'Row 2: use at most two decimal places.',
            ]);
    }

    public function test_absent_and_marks_together_are_a_contradiction(): void
    {
        $this->actingAsRole('teacher_pri');

        $this->save([$this->entry('ali', 55, ['absent' => true])])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['entries.0.marks' => 'Row 1: a student marked absent cannot also have marks. Clear the marks or untick absent.']);
    }

    public function test_an_empty_submission_is_refused(): void
    {
        $this->actingAsRole('teacher_pri');

        $this->save([])->assertUnprocessable()->assertJsonValidationErrors(['entries' => 'There are no marks to save.']);
    }

    public function test_a_pupil_from_another_class_or_school_is_refused(): void
    {
        $this->actingAsRole('teacher_pri');

        $this->putJson("/api/exams/{$this->exam->id}/marks", $this->body([
            ['student_id' => $this->otherStudent->id, 'marks' => 50],
        ]))->assertUnprocessable()
            ->assertJsonPath('code', 'STUDENT_NOT_IN_CLASS')
            ->assertJsonPath('details.student_ids', [$this->otherStudent->id]);

        $this->assertSame(0, ExamResult::count());
    }

    public function test_the_same_pupil_twice_in_one_batch_is_refused(): void
    {
        $this->actingAsRole('teacher_pri');

        $this->save([$this->entry('ali', 50), $this->entry('ali', 60)])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'DUPLICATE_STUDENT');
    }

    public function test_a_bad_row_leaves_earlier_good_rows_unsaved(): void
    {
        $this->actingAsRole('teacher_pri');

        $this->putJson("/api/exams/{$this->exam->id}/marks", $this->body([
            $this->entry('ali', 80),
            ['student_id' => $this->otherStudent->id, 'marks' => 50],
        ]))->assertUnprocessable();

        $this->assertSame(0, ExamResult::count());
    }

    public function test_a_class_or_subject_from_another_school_is_refused(): void
    {
        $this->actingAsRole('teacher_pri');

        $this->putJson("/api/exams/{$this->exam->id}/marks", ['school_class_id' => $this->otherClass->id, 'subject_id' => $this->math->id, 'entries' => [$this->entry('ali', 50)]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['school_class_id' => 'The selected class does not exist.']);

        $foreign = Subject::create(['school_id' => $this->otherSchool->id, 'name' => 'Physics']);
        $this->save([$this->entry('ali', 50)], $foreign)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['subject_id' => 'The selected subject does not exist.']);
    }

    // ── state and permissions ────────────────────────────────────────────────

    public function test_marks_cannot_be_entered_before_the_exam_is_opened(): void
    {
        $this->exam->update(['status' => Exam::STATUS_DRAFT]);
        $this->actingAsRole('teacher_pri');

        $this->save([$this->entry('ali', 50)])->assertStatus(409)->assertJsonPath('code', 'EXAM_NOT_OPEN');
        $this->getJson($this->gridUrl())->assertOk()->assertJsonPath('data.editable', false);
    }

    public function test_marks_cannot_be_changed_once_published(): void
    {
        $this->exam->update(['status' => Exam::STATUS_PUBLISHED]);
        $this->actingAsRole('teacher_pri');

        $this->save([$this->entry('ali', 50)])
            ->assertStatus(409)
            ->assertJsonPath('code', 'EXAM_PUBLISHED')
            ->assertJsonPath('message', 'These results are published. Unpublish the exam before changing marks.');
    }

    public function test_every_teaching_role_and_the_owner_can_enter_marks(): void
    {
        foreach (['teacher_pri', 'teacher_sec', 'academic_pri', 'academic_sec', 'head_teacher', 'headmaster', 'admin', 'superadmin'] as $role) {
            $this->actingAsRole($role);
            $this->save([$this->entry('ali', 50)])->assertOk();
        }
    }

    public function test_accountants_and_parents_cannot_enter_or_read_marks(): void
    {
        $this->actingAsRole('accountant');
        $this->save([$this->entry('ali', 50)])->assertForbidden();
        $this->getJson($this->gridUrl())->assertForbidden();

        $this->actingAsUser($this->makeParent($this->students['ali']));
        $this->save([$this->entry('ali', 50)])->assertForbidden();
        $this->getJson($this->gridUrl())->assertForbidden();
    }

    public function test_the_unauthenticated_are_turned_away(): void
    {
        $this->save([$this->entry('ali', 50)])->assertUnauthorized();
    }

    public function test_the_person_who_entered_a_mark_is_recorded(): void
    {
        $this->actingAsRole('teacher_pri');
        $this->save([$this->entry('ali', 50)])->assertOk();

        $this->assertNotNull(ExamResult::firstOrFail()->entered_by);
    }
}
