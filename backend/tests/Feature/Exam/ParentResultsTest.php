<?php

namespace Tests\Feature\Exam;

use App\Enums\UserRole;
use App\Models\Exam;
use App\Models\SchoolNotification;
use App\Models\User;
use Illuminate\Testing\TestResponse;

class ParentResultsTest extends ExamTestCase
{
    private Exam $published;

    private User $parent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assignSubjects();
        $this->published = $this->makeExam(Exam::STATUS_OPEN, ['name' => 'Term 1 Terminal']);
        $this->seedMarks($this->published, [
            'ali' => ['math' => 90, 'english' => 80],
            'baraka' => ['math' => 70, 'english' => 70],
        ]);
        $this->published->update(['status' => Exam::STATUS_PUBLISHED, 'published_at' => now()]);

        // Ali's parent; Baraka belongs to someone else.
        $this->parent = $this->makeParent($this->students['ali']);
    }

    private function list(string $student): TestResponse
    {
        return $this->actingAsUser($this->parent)->getJson('/api/parent/exam-results?student_id='.$this->students[$student]->id);
    }

    public function test_a_parent_sees_the_published_exams_of_their_child(): void
    {
        $response = $this->list('ali')->assertOk();

        $response->assertJsonPath('student.name', 'Ali Juma')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Term 1 Terminal')
            ->assertJsonPath('data.0.term', 'Muhula 1');
    }

    public function test_unpublished_exams_are_invisible_to_parents(): void
    {
        $draft = $this->makeExam(Exam::STATUS_OPEN, ['name' => 'Still marking']);
        $this->seedMarks($draft, ['ali' => ['math' => 60]]);

        $names = collect($this->list('ali')->json('data'))->pluck('name')->all();

        $this->assertSame(['Term 1 Terminal'], $names);
    }

    public function test_an_exam_the_child_did_not_sit_is_not_listed(): void
    {
        $other = $this->makeExam(Exam::STATUS_PUBLISHED, ['name' => 'Only for Baraka']);
        $this->seedMarks($other, ['baraka' => ['math' => 60]]);

        $this->assertSame(['Term 1 Terminal'], collect($this->list('ali')->json('data'))->pluck('name')->all());
    }

    public function test_a_parent_opens_the_report_card_of_their_child(): void
    {
        $this->actingAsUser($this->parent)
            ->getJson("/api/parent/exam-results/{$this->published->id}?student_id={$this->students['ali']->id}")
            ->assertOk()
            ->assertJsonPath('data.student.full_name', 'Ali Juma')
            ->assertJsonPath('data.summary.position', 1)
            ->assertJsonPath('data.summary.grade', 'A');
    }

    public function test_a_parent_cannot_see_another_familys_child(): void
    {
        $this->list('baraka')->assertForbidden();

        $this->getJson("/api/parent/exam-results/{$this->published->id}?student_id={$this->students['baraka']->id}")->assertForbidden();
        $this->get("/api/parent/exam-results/{$this->published->id}/pdf?student_id={$this->students['baraka']->id}")->assertForbidden();
    }

    public function test_a_parent_cannot_open_an_unpublished_exam_even_by_id(): void
    {
        $draft = $this->makeExam(Exam::STATUS_OPEN, ['name' => 'Still marking']);
        $this->seedMarks($draft, ['ali' => ['math' => 60]]);

        $this->actingAsUser($this->parent)
            ->getJson("/api/parent/exam-results/{$draft->id}?student_id={$this->students['ali']->id}")
            ->assertNotFound();
    }

    public function test_unpublishing_hides_results_from_parents_again(): void
    {
        $this->actingAsRole('head_teacher')->postJson("/api/exams/{$this->published->id}/unpublish", ['reason' => 'A wrong mark was found'])->assertOk();

        $this->assertSame([], $this->list('ali')->json('data'));
    }

    public function test_the_student_id_is_required(): void
    {
        $this->actingAsUser($this->parent)->getJson('/api/parent/exam-results')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('student_id');
    }

    public function test_a_parent_can_download_the_report_card_pdf(): void
    {
        $response = $this->actingAsUser($this->parent)
            ->get("/api/parent/exam-results/{$this->published->id}/pdf?student_id={$this->students['ali']->id}")
            ->assertOk();

        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_a_user_without_a_guardian_record_is_refused(): void
    {
        $orphan = User::factory()->create(['school_id' => $this->school->id]);
        $orphan->assignRole(UserRole::Parent->value);

        $this->actingAsUser($orphan)
            ->getJson('/api/parent/exam-results?student_id='.$this->students['ali']->id)
            ->assertForbidden();
    }

    public function test_staff_cannot_use_the_parent_endpoints(): void
    {
        $this->actingAsRole('head_teacher')
            ->getJson('/api/parent/exam-results?student_id='.$this->students['ali']->id)
            ->assertForbidden();
    }

    public function test_the_unauthenticated_are_turned_away(): void
    {
        $this->getJson('/api/parent/exam-results?student_id=1')->assertUnauthorized();
    }

    public function test_publishing_leaves_a_notification_staff_can_read(): void
    {
        $exam = $this->makeExam(Exam::STATUS_OPEN, ['name' => 'Term 1 Mid-term']);
        $this->seedMarks($exam, [
            'ali' => ['math' => 90, 'english' => 80],
            'baraka' => ['math' => 70, 'english' => 70],
            'chausiku' => ['math' => 70, 'english' => 70],
        ]);

        $this->actingAsRole('head_teacher')->postJson("/api/exams/{$exam->id}/publish")->assertOk();
        $this->assertSame(1, SchoolNotification::where('type', 'exam_published')->count());

        $titles = collect($this->actingAsRole('teacher_pri')->getJson('/api/notifications')->assertOk()->json('data'))->pluck('title');
        $this->assertTrue($titles->contains(fn ($title) => str_contains($title, 'Term 1 Mid-term')));

        // Parents have no notification inbox; they see results in their portal.
        $this->actingAsUser($this->parent)->getJson('/api/notifications')->assertForbidden();
    }
}
