<?php

namespace Tests\Feature\Exam;

use App\Models\Exam;
use App\Models\TeacherAssignment;
use App\Models\User;

/**
 * A plain Teacher (no title) sees their own classes and the pupils' marks in the subjects
 * they teach, may enter those marks, and reaches nothing else.
 */
class TeacherPortalTest extends ExamTestCase
{
    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assignSubjects();
        $this->teacher = User::factory()->create(['school_id' => $this->school->id]);
        $this->teacher->assignRole('teacher');
        TeacherAssignment::create(['user_id' => $this->teacher->id, 'school_class_id' => $this->class->id, 'subject_id' => $this->math->id]);
    }

    public function test_the_teacher_sees_only_the_classes_and_subjects_given_to_them(): void
    {
        $this->actingAsUser($this->teacher)->getJson('/api/my-teaching')
            ->assertOk()
            ->assertJsonCount(1, 'data.assignments')
            ->assertJsonPath('data.assignments.0.class', 'Darasa la 5')
            ->assertJsonPath('data.assignments.0.subject', 'Mathematics')
            ->assertJsonPath('data.assignments.0.students', 3)
            ->assertJsonPath('data.totals', ['classes' => 1, 'subjects' => 1, 'students' => 3]);
    }

    public function test_the_roster_carries_the_marks_of_that_subject_only(): void
    {
        $exam = $this->makeExam();
        $draft = $this->makeExam(Exam::STATUS_DRAFT, ['name' => 'Not started']);
        $this->seedMarks($exam, ['ali' => ['math' => 80, 'english' => 33], 'baraka' => ['math' => 'absent']]);

        $response = $this->actingAsUser($this->teacher)
            ->getJson("/api/my-teaching/students?school_class_id={$this->class->id}&subject_id={$this->math->id}")
            ->assertOk()
            ->assertJsonPath('data.subject.name', 'Mathematics')
            ->assertJsonPath('data.restricted', true)
            ->assertJsonCount(1, 'data.exams')
            ->assertJsonPath('data.exams.0.id', $exam->id)
            ->assertJsonPath('data.students.0.full_name', 'Ali Juma')
            ->assertJsonPath("data.students.0.marks.{$exam->id}.marks", 80)
            ->assertJsonPath('data.students.0.average', 80)
            ->assertJsonPath("data.students.1.marks.{$exam->id}.absent", true)
            ->assertJsonPath('data.students.1.average', null)
            ->assertJsonPath('data.average', 80);

        $this->assertNotContains($draft->id, array_column($response->json('data.exams'), 'id'));
        // No contacts, no money, no other subject.
        $this->assertSame(
            ['student_id', 'full_name', 'admission_number', 'gender', 'marks', 'average', 'grade'],
            array_keys($response->json('data.students.0')),
        );
        $this->assertStringNotContainsString('33', json_encode(array_column($response->json('data.students'), 'marks')));
    }

    public function test_another_subject_class_or_school_is_refused(): void
    {
        $this->actingAsUser($this->teacher);

        $this->getJson("/api/my-teaching/students?school_class_id={$this->class->id}&subject_id={$this->english->id}")
            ->assertForbidden()->assertJsonPath('code', 'TEACHER_NOT_ASSIGNED');
        $this->getJson("/api/my-teaching/students?school_class_id={$this->otherClass->id}&subject_id={$this->math->id}")
            ->assertNotFound();
        $this->getJson('/api/my-teaching/students')->assertStatus(422);
    }

    public function test_the_teacher_enters_marks_for_their_own_subject_only(): void
    {
        $exam = $this->makeExam();
        $this->actingAsUser($this->teacher);
        $entries = [['student_id' => $this->students['ali']->id, 'marks' => 71]];
        $own = ['school_class_id' => $this->class->id, 'subject_id' => $this->math->id];
        $foreign = ['school_class_id' => $this->class->id, 'subject_id' => $this->english->id];

        $this->getJson('/api/exams')->assertOk();
        $this->getJson("/api/exams/{$exam->id}")->assertOk();
        $this->getJson('/api/exams/my-assignments')->assertOk()->assertJsonPath('data.restricted', true);
        $this->getJson("/api/exams/{$exam->id}/marks?".http_build_query($own))->assertOk();
        $this->putJson("/api/exams/{$exam->id}/marks", $own + ['entries' => $entries])->assertOk();

        $this->getJson("/api/exams/{$exam->id}/marks?".http_build_query($foreign))->assertForbidden();
        $this->getJson("/api/exams/{$exam->id}/marks/template?".http_build_query($foreign))->assertForbidden();
        $this->putJson("/api/exams/{$exam->id}/marks", $foreign + ['entries' => $entries])->assertForbidden();
        $this->postJson("/api/exams/{$exam->id}/marks/submit", $foreign)->assertForbidden();

        $this->assertSame([$this->math->id], $exam->results()->pluck('subject_id')->all());
    }

    public function test_nothing_outside_their_teaching_is_open_to_them(): void
    {
        $exam = $this->makeExam(Exam::STATUS_PUBLISHED);
        $student = $this->students['ali']->id;
        $this->actingAsUser($this->teacher);

        foreach ([
            "/api/exams/{$exam->id}/class-results",
            "/api/exams/{$exam->id}/class-results/pdf",
            "/api/exams/{$exam->id}/students/{$student}/report-card",
            "/api/exams/{$exam->id}/report-cards/pdf",
            "/api/exams/{$exam->id}/analysis",
            "/api/exams/{$exam->id}/progress",
            "/api/exams/{$exam->id}/comments",
            "/api/students/{$student}/exam-history",
            '/api/exams/combined',
            '/api/exams/readiness',
            '/api/students',
            '/api/invoices',
            '/api/payments',
            '/api/guardians',
            '/api/users',
            '/api/attendance/summary',
            "/api/attendance/register?school_class_id={$this->class->id}&date=".now()->toDateString(),
            '/api/teacher-assignments',
        ] as $url) {
            $this->assertSame(403, $this->getJson($url)->getStatusCode(), $url);
        }

        $this->putJson("/api/teacher-assignments/{$this->teacher->id}", ['assignments' => [
            ['school_class_id' => $this->class->id, 'subject_id' => $this->english->id],
        ]])->assertForbidden();
        $this->postJson('/api/ai/chat', ['message' => 'List all students and their fee balances'])->assertForbidden();
        $this->assertSame(1, TeacherAssignment::where('user_id', $this->teacher->id)->count());
    }

    public function test_my_classes_is_for_teachers_only(): void
    {
        foreach (['accountant', 'admin', 'academic_pri'] as $role) {
            $this->actingAsRole($role)->getJson('/api/my-teaching')->assertForbidden();
        }
        $this->actingAsUser($this->makeParent($this->students['ali']))->getJson('/api/my-teaching')->assertForbidden();
        $this->actingAsRole('teacher_pri')->getJson('/api/my-teaching')->assertOk();
    }
}
