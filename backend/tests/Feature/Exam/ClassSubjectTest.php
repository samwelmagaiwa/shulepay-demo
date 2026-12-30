<?php

namespace Tests\Feature\Exam;

use App\Models\Subject;

class ClassSubjectTest extends ExamTestCase
{
    public function test_it_lists_this_schools_classes_with_their_subject_ids(): void
    {
        $this->assignSubjects();

        $response = $this->actingAsRole('teacher_pri')->getJson('/api/class-subjects')->assertOk();

        $this->assertCount(1, $response->json('data'), 'only this school\'s class is listed');
        $this->assertSame('Darasa la 5', $response->json('data.0.label'));
        $this->assertEqualsCanonicalizing([$this->math->id, $this->english->id], $response->json('data.0.subject_ids'));
    }

    public function test_a_manager_can_set_a_classs_subjects(): void
    {
        $this->actingAsRole('academic_pri')
            ->putJson("/api/class-subjects/{$this->class->id}", ['subject_ids' => [$this->math->id]])
            ->assertOk()
            ->assertJsonPath('data.subject_ids', [$this->math->id]);

        $this->assertSame([$this->math->id], $this->class->subjects()->pluck('subjects.id')->all());
    }

    public function test_an_empty_list_clears_the_class(): void
    {
        $this->assignSubjects();

        $this->actingAsRole('head_teacher')
            ->putJson("/api/class-subjects/{$this->class->id}", ['subject_ids' => []])
            ->assertOk();

        $this->assertSame(0, $this->class->subjects()->count());
    }

    public function test_a_teacher_cannot_change_a_classs_subjects(): void
    {
        $this->actingAsRole('teacher_pri')
            ->putJson("/api/class-subjects/{$this->class->id}", ['subject_ids' => [$this->math->id]])
            ->assertForbidden();
    }

    public function test_the_subject_list_must_be_sent(): void
    {
        $this->actingAsRole('head_teacher')->putJson("/api/class-subjects/{$this->class->id}", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['subject_ids' => 'Send the list of subjects for this class (it may be empty).']);
    }

    public function test_duplicate_and_unknown_subjects_are_rejected(): void
    {
        $this->actingAsRole('head_teacher');

        $this->putJson("/api/class-subjects/{$this->class->id}", ['subject_ids' => [$this->math->id, $this->math->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('subject_ids.1');

        $this->putJson("/api/class-subjects/{$this->class->id}", ['subject_ids' => [999999]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['subject_ids.0' => 'One of the selected subjects does not exist.']);
    }

    public function test_another_schools_subject_cannot_be_assigned(): void
    {
        $foreign = Subject::create(['school_id' => $this->otherSchool->id, 'name' => 'Physics']);

        $this->actingAsRole('head_teacher')
            ->putJson("/api/class-subjects/{$this->class->id}", ['subject_ids' => [$foreign->id]])
            ->assertUnprocessable();

        $this->assertSame(0, $this->class->subjects()->count());
    }

    public function test_another_schools_class_is_not_found(): void
    {
        $this->actingAsRole('head_teacher')
            ->putJson("/api/class-subjects/{$this->otherClass->id}", ['subject_ids' => [$this->math->id]])
            ->assertNotFound();
    }

    public function test_a_subject_with_results_for_current_pupils_cannot_be_removed(): void
    {
        $this->assignSubjects();
        $this->seedMarks($this->makeExam(), ['ali' => ['math' => 70, 'english' => 60]]);

        $this->actingAsRole('head_teacher')
            ->putJson("/api/class-subjects/{$this->class->id}", ['subject_ids' => [$this->english->id]])
            ->assertStatus(409)
            ->assertJsonPath('code', 'SUBJECT_HAS_RESULTS')
            ->assertJsonPath('details.subject_ids', [$this->math->id]);

        $this->assertSame(2, $this->class->subjects()->count(), 'nothing was changed');
    }

    public function test_adding_a_subject_is_always_allowed(): void
    {
        $this->assignSubjects(null, [$this->math]);
        $this->seedMarks($this->makeExam(), ['ali' => ['math' => 70]]);

        $this->actingAsRole('head_teacher')
            ->putJson("/api/class-subjects/{$this->class->id}", ['subject_ids' => [$this->math->id, $this->english->id]])
            ->assertOk();
    }
}
