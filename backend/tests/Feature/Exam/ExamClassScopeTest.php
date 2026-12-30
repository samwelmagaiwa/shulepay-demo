<?php

namespace Tests\Feature\Exam;

use App\Models\Exam;
use App\Models\SchoolClass;

class ExamClassScopeTest extends ExamTestCase
{
    private SchoolClass $classTwo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classTwo = SchoolClass::create(['school_id' => $this->school->id, 'name' => 'Darasa la 6', 'sort_order' => 6]);
        $this->enrol('Neema', 'Kessy', $this->classTwo, $this->year, $this->school, 'MSG-NEE');
        $this->assignSubjects();
        $this->assignSubjects($this->classTwo);
    }

    private function payload(array $extra = []): array
    {
        return $extra + ['name' => 'Mid-term', 'type' => 'midterm', 'term_id' => $this->term->id];
    }

    public function test_an_exam_is_school_wide_unless_told_otherwise(): void
    {
        $this->actingAsRole('admin')->postJson('/api/exams', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.all_classes', true)
            ->assertJsonPath('data.class_ids', []);
    }

    public function test_an_exam_can_be_limited_to_specific_classes(): void
    {
        $this->actingAsRole('admin')
            ->postJson('/api/exams', $this->payload(['all_classes' => false, 'class_ids' => [$this->class->id]]))
            ->assertCreated()
            ->assertJsonPath('data.all_classes', false)
            ->assertJsonPath('data.class_ids', [$this->class->id]);
    }

    public function test_limiting_to_classes_needs_at_least_one_valid_class_of_this_school(): void
    {
        $this->actingAsRole('admin');

        $this->postJson('/api/exams', $this->payload(['all_classes' => false]))
            ->assertUnprocessable()->assertJsonValidationErrors('class_ids');

        $this->postJson('/api/exams', $this->payload(['all_classes' => false, 'class_ids' => [$this->otherClass->id]]))
            ->assertUnprocessable()->assertJsonValidationErrors('class_ids.0');
    }

    public function test_marks_cannot_be_entered_for_a_class_outside_the_exam(): void
    {
        $exam = $this->makeExam(Exam::STATUS_OPEN, ['all_classes' => false]);
        $exam->classes()->sync([$this->class->id]);

        $query = "school_class_id={$this->classTwo->id}&subject_id={$this->math->id}";

        $this->actingAsRole('teacher_pri')->getJson("/api/exams/{$exam->id}/marks?$query")
            ->assertUnprocessable()->assertJsonPath('code', 'CLASS_NOT_IN_EXAM');

        $this->getJson("/api/exams/{$exam->id}/class-results?school_class_id={$this->classTwo->id}")
            ->assertUnprocessable()->assertJsonPath('code', 'CLASS_NOT_IN_EXAM');

        $this->getJson("/api/exams/{$exam->id}/marks?school_class_id={$this->class->id}&subject_id={$this->math->id}")->assertOk();
    }

    public function test_publishing_only_needs_marks_from_the_classes_in_the_exam(): void
    {
        $exam = $this->makeExam(Exam::STATUS_OPEN, ['all_classes' => false]);
        $exam->classes()->sync([$this->class->id]);
        $this->seedMarks($exam, [
            'ali' => ['math' => 50, 'english' => 60],
            'baraka' => ['math' => 55, 'english' => 65],
            'chausiku' => ['math' => 70, 'english' => 80],
        ]);

        $this->actingAsRole('admin')->postJson("/api/exams/{$exam->id}/publish")->assertOk();
    }

    public function test_classes_with_marks_cannot_be_dropped_from_an_exam(): void
    {
        $exam = $this->makeExam();
        $this->seedMarks($exam, ['ali' => ['math' => 50, 'english' => 60]]);

        $this->actingAsRole('admin')
            ->putJson("/api/exams/{$exam->id}", $this->payload(['all_classes' => false, 'class_ids' => [$this->classTwo->id]]))
            ->assertUnprocessable()->assertJsonPath('code', 'CLASS_HAS_MARKS');
    }

    public function test_switching_back_to_the_whole_school_clears_the_class_list(): void
    {
        $exam = $this->makeExam(Exam::STATUS_DRAFT, ['all_classes' => false]);
        $exam->classes()->sync([$this->class->id]);

        $this->actingAsRole('admin')
            ->putJson("/api/exams/{$exam->id}", $this->payload(['name' => $exam->name, 'all_classes' => true]))
            ->assertOk()->assertJsonPath('data.all_classes', true);

        $this->assertSame(0, $exam->classes()->count());
    }

    public function test_an_exam_cannot_be_opened_when_none_of_its_classes_has_subjects(): void
    {
        $this->classTwo->subjects()->sync([]);
        $exam = $this->makeExam(Exam::STATUS_DRAFT, ['all_classes' => false]);
        $exam->classes()->sync([$this->classTwo->id]);

        $this->actingAsRole('admin')->postJson("/api/exams/{$exam->id}/open")
            ->assertUnprocessable()->assertJsonPath('code', 'EXAM_NO_SUBJECTS');
    }

    public function test_readiness_reports_the_next_setup_step(): void
    {
        $this->actingAsRole('admin')->getJson('/api/exams/readiness')
            ->assertOk()
            ->assertJsonPath('data.ready', true)
            ->assertJsonPath('data.next', null);

        $this->class->subjects()->sync([]);
        $this->classTwo->subjects()->sync([]);

        $this->getJson('/api/exams/readiness')
            ->assertJsonPath('data.ready', false)
            ->assertJsonPath('data.next', 'class_subjects');
    }
}
