<?php

namespace Tests\Feature\Exam;

use App\Models\Subject;

class SubjectTest extends ExamTestCase
{
    public function test_staff_can_list_subjects_alphabetically_with_class_counts(): void
    {
        $this->assignSubjects(null, [$this->math]);

        $response = $this->actingAsRole('teacher_pri')->getJson('/api/subjects')->assertOk();

        $this->assertSame(['English', 'Mathematics'], collect($response->json('data'))->pluck('name')->all());
        $this->assertSame(1, collect($response->json('data'))->firstWhere('name', 'Mathematics')['classes_count']);
    }

    public function test_the_active_filter_hides_inactive_subjects(): void
    {
        $this->english->update(['is_active' => false]);

        $names = collect($this->actingAsRole('teacher_pri')->getJson('/api/subjects?active=1')->json('data'))->pluck('name');

        $this->assertSame(['Mathematics'], $names->all());
    }

    public function test_a_manager_can_create_a_subject_and_the_code_is_upper_cased(): void
    {
        $this->actingAsRole('academic_pri')
            ->postJson('/api/subjects', ['name' => '  Kiswahili ', 'code' => 'kis'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Kiswahili')
            ->assertJsonPath('data.code', 'KIS')
            ->assertJsonPath('data.is_active', true);

        $this->assertDatabaseHas('subjects', ['school_id' => $this->school->id, 'name' => 'Kiswahili']);
    }

    public function test_a_teacher_cannot_create_a_subject(): void
    {
        $this->actingAsRole('teacher_pri')->postJson('/api/subjects', ['name' => 'Science'])->assertForbidden();
    }

    public function test_a_subject_needs_a_name(): void
    {
        $this->actingAsRole('head_teacher')->postJson('/api/subjects', ['code' => 'X'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Please correct the following and try again.')
            ->assertJsonValidationErrors(['name' => 'Enter the subject name.']);
    }

    public function test_subject_names_must_be_unique_within_a_school(): void
    {
        $this->actingAsRole('head_teacher')->postJson('/api/subjects', ['name' => 'Mathematics'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => 'A subject with this name already exists.']);

        $this->postJson('/api/subjects', ['name' => 'Science', 'code' => 'math'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code' => 'Another subject already uses this code.']);
    }

    public function test_two_schools_may_use_the_same_subject_name(): void
    {
        $this->actingAsRole('head_teacher', $this->otherSchool)
            ->postJson('/api/subjects', ['name' => 'Mathematics', 'code' => 'MATH'])
            ->assertCreated();
    }

    public function test_a_subject_can_be_saved_unchanged_without_tripping_uniqueness(): void
    {
        $this->actingAsRole('head_teacher')
            ->putJson("/api/subjects/{$this->math->id}", ['name' => 'Mathematics', 'code' => 'MATH'])
            ->assertOk();
    }

    public function test_a_subject_can_be_deactivated(): void
    {
        $this->actingAsRole('head_teacher')
            ->putJson("/api/subjects/{$this->math->id}", ['name' => 'Mathematics', 'is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);
    }

    public function test_a_subject_with_results_cannot_be_deleted(): void
    {
        $this->assignSubjects();
        $this->seedMarks($this->makeExam(), ['ali' => ['math' => 70]]);

        $this->actingAsRole('head_teacher')->deleteJson("/api/subjects/{$this->math->id}")
            ->assertStatus(409)
            ->assertJsonPath('code', 'SUBJECT_IN_USE');

        $this->assertNotNull(Subject::find($this->math->id));
    }

    public function test_an_unused_subject_can_be_deleted(): void
    {
        $this->actingAsRole('head_teacher')->deleteJson("/api/subjects/{$this->english->id}")->assertOk();

        $this->assertNull(Subject::find($this->english->id));
    }

    public function test_another_schools_subject_is_invisible_and_untouchable(): void
    {
        $foreign = Subject::create(['school_id' => $this->otherSchool->id, 'name' => 'Physics', 'code' => 'PHY']);

        $this->actingAsRole('head_teacher');
        $this->getJson('/api/subjects')->assertJsonMissing(['name' => 'Physics']);
        $this->putJson("/api/subjects/{$foreign->id}", ['name' => 'Hacked'])->assertNotFound();
        $this->deleteJson("/api/subjects/{$foreign->id}")->assertNotFound();

        $this->assertSame('Physics', $foreign->fresh()->name);
    }

    public function test_parents_and_the_unauthenticated_are_locked_out(): void
    {
        $this->getJson('/api/subjects')->assertUnauthorized();

        $this->actingAsUser($this->makeParent($this->students['ali']))->getJson('/api/subjects')->assertForbidden();
    }
}
