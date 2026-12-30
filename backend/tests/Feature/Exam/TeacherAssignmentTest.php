<?php

namespace Tests\Feature\Exam;

use App\Models\Exam;
use App\Models\TeacherAssignment;
use App\Models\User;

class TeacherAssignmentTest extends ExamTestCase
{
    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assignSubjects();
        $this->teacher = User::factory()->create(['school_id' => $this->school->id]);
        $this->teacher->assignRole('teacher_pri');
    }

    private function gridUrl(Exam $exam): string
    {
        return "/api/exams/{$exam->id}/marks?school_class_id={$this->class->id}&subject_id={$this->math->id}";
    }

    private function assign(User $teacher, array $pairs): void
    {
        foreach ($pairs as [$class, $subject]) {
            TeacherAssignment::create(['user_id' => $teacher->id, 'school_class_id' => $class->id, 'subject_id' => $subject->id]);
        }
    }

    public function test_an_unassigned_teacher_cannot_open_or_save_marks(): void
    {
        $exam = $this->makeExam();
        $this->actingAsUser($this->teacher);

        $this->getJson($this->gridUrl($exam))->assertForbidden()->assertJsonPath('code', 'TEACHER_NOT_ASSIGNED');

        $this->putJson("/api/exams/{$exam->id}/marks", [
            'school_class_id' => $this->class->id, 'subject_id' => $this->math->id,
            'entries' => [['student_id' => $this->students['ali']->id, 'marks' => 50]],
        ])->assertForbidden()->assertJsonPath('code', 'TEACHER_NOT_ASSIGNED');

        $this->assertSame(0, $exam->results()->count());
    }

    public function test_an_assigned_teacher_can_enter_marks_only_for_their_own_subject(): void
    {
        $exam = $this->makeExam();
        $this->assign($this->teacher, [[$this->class, $this->math]]);
        $this->actingAsUser($this->teacher);

        $this->getJson($this->gridUrl($exam))->assertOk();
        $this->getJson("/api/exams/{$exam->id}/marks?school_class_id={$this->class->id}&subject_id={$this->english->id}")
            ->assertForbidden();
    }

    public function test_coordinators_heads_and_the_owner_are_not_restricted(): void
    {
        $exam = $this->makeExam();

        foreach (['academic_pri', 'head_teacher', 'admin'] as $role) {
            $this->actingAsRole($role)->getJson($this->gridUrl($exam))->assertOk();
        }
    }

    public function test_my_assignments_tells_the_ui_what_to_offer(): void
    {
        $this->assign($this->teacher, [[$this->class, $this->math]]);

        $this->actingAsUser($this->teacher)->getJson('/api/exams/my-assignments')
            ->assertOk()
            ->assertJsonPath('data.restricted', true)
            ->assertJsonPath('data.assignments.0.subject_id', $this->math->id);

        $this->actingAsRole('academic_sec')->getJson('/api/exams/my-assignments')
            ->assertJsonPath('data.restricted', false)
            ->assertJsonPath('data.assignments', []);
    }

    public function test_a_coordinator_can_assign_a_teacher_and_replace_the_assignments(): void
    {
        $this->actingAsRole('academic_pri');

        $this->putJson("/api/teacher-assignments/{$this->teacher->id}", ['assignments' => [
            ['school_class_id' => $this->class->id, 'subject_id' => $this->math->id],
            ['school_class_id' => $this->class->id, 'subject_id' => $this->english->id],
            ['school_class_id' => $this->class->id, 'subject_id' => $this->english->id],
        ]])->assertOk()->assertJsonPath('data.count', 2);

        $this->putJson("/api/teacher-assignments/{$this->teacher->id}", ['assignments' => [
            ['school_class_id' => $this->class->id, 'subject_id' => $this->english->id],
        ]])->assertOk();

        $this->assertSame([$this->english->id], TeacherAssignment::where('user_id', $this->teacher->id)->pluck('subject_id')->all());

        $this->putJson("/api/teacher-assignments/{$this->teacher->id}", ['assignments' => []])->assertOk();
        $this->assertSame(0, TeacherAssignment::count());
    }

    public function test_a_subject_the_class_does_not_sit_cannot_be_assigned(): void
    {
        $this->class->subjects()->sync([$this->math->id]);

        $this->actingAsRole('academic_pri')
            ->putJson("/api/teacher-assignments/{$this->teacher->id}", ['assignments' => [
                ['school_class_id' => $this->class->id, 'subject_id' => $this->english->id],
            ]])->assertUnprocessable()->assertJsonPath('code', 'SUBJECT_NOT_IN_CLASS');
    }

    public function test_only_classroom_teachers_can_be_assigned_and_only_from_this_school(): void
    {
        $head = User::factory()->create(['school_id' => $this->school->id]);
        $head->assignRole('head_teacher');
        $foreign = User::factory()->create(['school_id' => $this->otherSchool->id]);
        $foreign->assignRole('teacher_pri');
        $body = ['assignments' => [['school_class_id' => $this->class->id, 'subject_id' => $this->math->id]]];

        $this->actingAsRole('academic_pri');
        $this->putJson("/api/teacher-assignments/{$head->id}", $body)->assertUnprocessable()->assertJsonPath('code', 'NOT_A_TEACHER');
        $this->putJson("/api/teacher-assignments/{$foreign->id}", $body)->assertNotFound();
    }

    public function test_the_teacher_list_shows_this_schools_teachers_with_their_assignments(): void
    {
        $foreign = User::factory()->create(['school_id' => $this->otherSchool->id]);
        $foreign->assignRole('teacher_pri');
        $this->assign($this->teacher, [[$this->class, $this->math]]);

        $response = $this->actingAsRole('academic_pri')->getJson('/api/teacher-assignments')->assertOk();

        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($this->teacher->id));
        $this->assertFalse($ids->contains($foreign->id));
    }

    public function test_teachers_cannot_manage_assignments(): void
    {
        $this->actingAsUser($this->teacher)->getJson('/api/teacher-assignments')->assertForbidden();
        $this->putJson("/api/teacher-assignments/{$this->teacher->id}", ['assignments' => []])->assertForbidden();
    }
}
