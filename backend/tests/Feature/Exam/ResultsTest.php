<?php

namespace Tests\Feature\Exam;

use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\SchoolClass;
use App\Models\Student;
use Illuminate\Testing\TestResponse;

/**
 * Primary scale used throughout: A 81+, B 61+, C 41+, D 21+, E below.
 *
 * Standard data — Ali 90/80 (170), Baraka 70/70 (140), Chausiku 70/70 (140):
 *   positions 1, 2, 2 (a tie shares a position); Mathematics average 76.67.
 */
class ResultsTest extends ExamTestCase
{
    private Exam $exam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assignSubjects();
        $this->exam = $this->makeExam();
    }

    private function standardMarks(): void
    {
        $this->seedMarks($this->exam, [
            'ali' => ['math' => 90, 'english' => 80],
            'baraka' => ['math' => 70, 'english' => 70],
            'chausiku' => ['math' => 70, 'english' => 70],
        ]);
    }

    private function classResults(): TestResponse
    {
        return $this->actingAsRole('teacher_pri')
            ->getJson("/api/exams/{$this->exam->id}/class-results?school_class_id={$this->class->id}")
            ->assertOk();
    }

    private function row(TestResponse $response, string $student): ?array
    {
        return collect($response->json('data.rows'))->firstWhere('student_id', $this->students[$student]->id);
    }

    private function cardUrl(Student $student, string $suffix = ''): string
    {
        return "/api/exams/{$this->exam->id}/students/{$student->id}/report-card{$suffix}";
    }

    // ── class results ────────────────────────────────────────────────────────

    public function test_totals_averages_grades_and_points_are_computed(): void
    {
        $this->standardMarks();
        $response = $this->classResults();

        $ali = $this->row($response, 'ali');
        $this->assertEquals(170, $ali['total']);
        $this->assertEquals(85, $ali['average']);
        $this->assertSame('A', $ali['grade']);
        $this->assertSame(3, $ali['total_points'], 'A (1) + B (2)');
        $this->assertSame(2, $ali['subjects_count']);

        $baraka = $this->row($response, 'baraka');
        $this->assertEquals(140, $baraka['total']);
        $this->assertEquals(70, $baraka['average']);
        $this->assertSame('B', $baraka['grade']);
        $this->assertSame(4, $baraka['total_points']);
    }

    public function test_tied_pupils_share_a_position_and_the_next_one_skips(): void
    {
        $this->standardMarks();
        $response = $this->classResults();

        $this->assertSame(1, $this->row($response, 'ali')['position']);
        $this->assertSame(2, $this->row($response, 'baraka')['position']);
        $this->assertSame(2, $this->row($response, 'chausiku')['position']);
    }

    public function test_a_tie_for_first_pushes_the_next_pupil_to_third(): void
    {
        $this->seedMarks($this->exam, [
            'ali' => ['math' => 80, 'english' => 80],
            'baraka' => ['math' => 80, 'english' => 80],
            'chausiku' => ['math' => 50, 'english' => 50],
        ]);
        $response = $this->classResults();

        $this->assertSame([1, 1, 3], collect($response->json('data.rows'))->pluck('position')->all());
    }

    public function test_rows_come_back_best_first_then_alphabetically_within_a_tie(): void
    {
        $this->standardMarks();

        $names = collect($this->classResults()->json('data.rows'))->pluck('full_name')->all();

        $this->assertSame(['Ali Juma', 'Baraka Said', 'Chausiku Omari'], $names);
    }

    public function test_each_subject_gets_its_own_positions_and_class_statistics(): void
    {
        $this->standardMarks();
        $response = $this->classResults();
        $mathId = $this->math->id;

        $this->assertSame(1, $this->row($response, 'ali')['cells'][$mathId]['position']);
        $this->assertSame(2, $this->row($response, 'baraka')['cells'][$mathId]['position']);

        $math = collect($response->json('data.subjects'))->firstWhere('id', $mathId);
        $this->assertEquals(76.67, $math['average']);
        $this->assertEquals(90, $math['highest']);
        $this->assertEquals(70, $math['lowest']);
        $this->assertSame(3, $math['sat']);
    }

    public function test_class_summary_reports_the_average_and_grade_distribution(): void
    {
        $this->standardMarks();
        $response = $this->classResults();

        $response->assertJsonPath('data.summary.class_size', 3)
            ->assertJsonPath('data.summary.ranked', 3)
            ->assertJsonPath('data.summary.complete', true)
            ->assertJsonPath('data.summary.grade_distribution', ['A' => 1, 'B' => 2, 'C' => 0, 'D' => 0, 'E' => 0]);
        $this->assertEquals(75, $response->json('data.summary.class_average'));
        $this->assertEquals(170, $response->json('data.summary.top_total'));
    }

    public function test_an_absent_pupil_is_not_penalised_or_counted_missing(): void
    {
        $this->seedMarks($this->exam, [
            'ali' => ['math' => 90, 'english' => 80],
            'baraka' => ['math' => 70, 'english' => 'absent'],
        ]);
        $response = $this->classResults();

        $baraka = $this->row($response, 'baraka');
        $this->assertEquals(70, $baraka['total']);
        $this->assertEquals(70, $baraka['average'], 'averaged over the papers actually sat');
        $this->assertSame(0, $baraka['missing']);
        $this->assertTrue($baraka['cells'][$this->english->id]['absent']);
        $this->assertNull($baraka['cells'][$this->english->id]['grade']);

        $english = collect($response->json('data.subjects'))->firstWhere('id', $this->english->id);
        $this->assertSame(1, $english['absent']);
        $this->assertSame(1, $english['sat']);
    }

    public function test_missing_marks_are_counted_and_make_the_class_incomplete(): void
    {
        $this->seedMarks($this->exam, ['ali' => ['math' => 90, 'english' => 80], 'chausiku' => ['math' => 55]]);
        $response = $this->classResults();

        $this->assertSame(1, $this->row($response, 'chausiku')['missing']);
        $this->assertSame(2, $this->row($response, 'baraka')['missing']);
        $response->assertJsonPath('data.summary.complete', false)->assertJsonPath('data.summary.missing_cells', 3);
    }

    public function test_a_pupil_with_no_marks_at_all_has_no_position(): void
    {
        $this->seedMarks($this->exam, ['ali' => ['math' => 90, 'english' => 80]]);
        $response = $this->classResults();

        $baraka = $this->row($response, 'baraka');
        $this->assertNull($baraka['position']);
        $this->assertNull($baraka['total']);
        $this->assertNull($baraka['average']);
        $this->assertNull($baraka['grade']);
        $response->assertJsonPath('data.summary.ranked', 1);
    }

    public function test_zero_marks_still_count_and_rank(): void
    {
        $this->seedMarks($this->exam, ['ali' => ['math' => 0, 'english' => 0]]);

        $ali = $this->row($this->classResults(), 'ali');

        $this->assertEquals(0, $ali['total']);
        $this->assertSame('E', $ali['grade']);
        $this->assertSame(1, $ali['position']);
    }

    public function test_only_subjects_the_class_sits_are_reported(): void
    {
        $this->assignSubjects(null, [$this->math]);
        $this->standardMarks();

        $response = $this->classResults();

        $this->assertSame(['Mathematics'], collect($response->json('data.subjects'))->pluck('name')->all());
        $this->assertEquals(90, $this->row($response, 'ali')['total'], 'English marks are ignored');
    }

    public function test_transferred_pupils_and_other_classes_are_excluded(): void
    {
        $this->standardMarks();
        Enrollment::where('student_id', $this->students['chausiku']->id)->update(['status' => 'transferred']);

        $response = $this->classResults();

        $response->assertJsonPath('data.summary.class_size', 2);
        $this->assertNull($this->row($response, 'chausiku'));
    }

    public function test_a_class_from_another_school_is_refused(): void
    {
        $this->actingAsRole('teacher_pri')
            ->getJson("/api/exams/{$this->exam->id}/class-results?school_class_id={$this->otherClass->id}")
            ->assertUnprocessable();
    }

    public function test_the_class_parameter_is_required(): void
    {
        $this->actingAsRole('teacher_pri')->getJson("/api/exams/{$this->exam->id}/class-results")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['school_class_id' => 'Choose a class.']);
    }

    // ── report card ──────────────────────────────────────────────────────────

    public function test_a_report_card_lists_each_subject_with_position_and_class_average(): void
    {
        $this->standardMarks();

        $response = $this->actingAsRole('teacher_pri')->getJson($this->cardUrl($this->students['baraka']))->assertOk();

        $response->assertJsonPath('data.student.full_name', 'Baraka Said')
            ->assertJsonPath('data.student.admission_number', 'MSG-BAR')
            ->assertJsonPath('data.student.class', 'Darasa la 5')
            ->assertJsonPath('data.exam.name', 'Term 1 Mid-term')
            ->assertJsonPath('data.exam.term', 'Muhula 1')
            ->assertJsonPath('data.summary.position', 2)
            ->assertJsonPath('data.summary.class_size', 3)
            ->assertJsonPath('data.summary.grade', 'B')
            ->assertJsonPath('data.summary.remark', 'Very Good');

        $subjects = collect($response->json('data.subjects'));
        $this->assertSame(['English', 'Mathematics'], $subjects->pluck('name')->all());
        $math = $subjects->firstWhere('name', 'Mathematics');
        $this->assertEquals(70, $math['marks']);
        $this->assertSame('B', $math['grade']);
        $this->assertSame(2, $math['position']);
        $this->assertEquals(76.67, $math['class_average']);
    }

    public function test_a_report_card_carries_the_grade_legend(): void
    {
        $this->standardMarks();

        $legend = $this->actingAsRole('teacher_pri')->getJson($this->cardUrl($this->students['ali']))->json('data.legend');

        $this->assertSame(['A', 'B', 'C', 'D', 'E'], collect($legend)->pluck('grade')->all());
        $this->assertEquals(81, $legend[0]['from']);
        $this->assertEquals(100, $legend[0]['to']);
    }

    public function test_a_pupil_not_in_any_class_has_no_report_card(): void
    {
        $stranger = Student::create(['first_name' => 'Hana', 'last_name' => 'Hakuna', 'status' => 'active']);

        $this->actingAsRole('teacher_pri')->getJson($this->cardUrl($stranger))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'STUDENT_NOT_ENROLLED');
    }

    public function test_another_schools_pupil_has_no_report_card_here(): void
    {
        $this->actingAsRole('teacher_pri')->getJson($this->cardUrl($this->otherStudent))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'STUDENT_NOT_ENROLLED');
    }

    // ── published results are frozen ─────────────────────────────────────────

    public function test_a_published_exam_keeps_the_scale_it_was_published_with(): void
    {
        $this->standardMarks();
        $this->actingAsRole('head_teacher')->postJson("/api/exams/{$this->exam->id}/publish")->assertOk();

        $this->putJson('/api/grading-scale', ['bands' => [
            ['grade' => 'P', 'min_marks' => 95],
            ['grade' => 'F', 'min_marks' => 0],
        ]])->assertOk();

        $ali = $this->getJson($this->cardUrl($this->students['ali']))->json('data');

        $this->assertSame('A', $ali['summary']['grade'], 'overall grade still uses the published scale');
        $this->assertSame('A', collect($ali['subjects'])->firstWhere('name', 'Mathematics')['grade']);
        $this->assertSame(['A', 'B', 'C', 'D', 'E'], collect($ali['legend'])->pluck('grade')->all());
    }

    public function test_an_unpublished_exam_follows_the_live_scale(): void
    {
        $this->standardMarks();
        $this->actingAsRole('head_teacher')->putJson('/api/grading-scale', ['bands' => [
            ['grade' => 'P', 'min_marks' => 50],
            ['grade' => 'F', 'min_marks' => 0],
        ]])->assertOk();

        $this->assertSame('P', $this->getJson($this->cardUrl($this->students['ali']))->json('data.summary.grade'));
    }

    // ── PDFs ─────────────────────────────────────────────────────────────────

    public function test_a_report_card_pdf_is_a_real_pdf_with_a_sensible_filename(): void
    {
        $this->standardMarks();

        $response = $this->actingAsRole('teacher_pri')->get($this->cardUrl($this->students['ali'], '/pdf'))->assertOk();

        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString('Report-Card-msg-ali.pdf', $response->headers->get('Content-Disposition'));
    }

    public function test_a_class_results_pdf_renders_even_with_incomplete_marks(): void
    {
        $this->seedMarks($this->exam, ['ali' => ['math' => 90]]);

        $response = $this->actingAsRole('teacher_pri')
            ->get("/api/exams/{$this->exam->id}/class-results/pdf?school_class_id={$this->class->id}")
            ->assertOk();

        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_every_report_card_of_a_class_prints_in_one_document(): void
    {
        $this->standardMarks();

        $response = $this->actingAsRole('teacher_pri')
            ->get("/api/exams/{$this->exam->id}/report-cards/pdf?school_class_id={$this->class->id}")
            ->assertOk();

        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString('Report-Cards-', $response->headers->get('Content-Disposition'));
    }

    public function test_printing_report_cards_for_an_empty_class_is_refused(): void
    {
        $empty = SchoolClass::create(['school_id' => $this->school->id, 'name' => 'Darasa la 6', 'sort_order' => 6]);

        $this->actingAsRole('teacher_pri')
            ->getJson("/api/exams/{$this->exam->id}/report-cards/pdf?school_class_id={$empty->id}")
            ->assertUnprocessable();
    }

    public function test_a_report_card_pdf_renders_for_an_absent_and_partly_marked_pupil(): void
    {
        $this->seedMarks($this->exam, ['baraka' => ['math' => 'absent']]);

        $this->actingAsRole('teacher_pri')->get($this->cardUrl($this->students['baraka'], '/pdf'))->assertOk();
        $this->get($this->cardUrl($this->students['chausiku'], '/pdf'))->assertOk();
    }

    // ── permissions ──────────────────────────────────────────────────────────

    public function test_accountants_and_parents_cannot_open_staff_result_views(): void
    {
        $this->standardMarks();
        $urls = [
            "/api/exams/{$this->exam->id}/class-results?school_class_id={$this->class->id}",
            $this->cardUrl($this->students['ali']),
            $this->cardUrl($this->students['ali'], '/pdf'),
            "/api/exams/{$this->exam->id}/report-cards/pdf?school_class_id={$this->class->id}",
        ];

        $this->actingAsRole('accountant');
        foreach ($urls as $url) {
            $this->getJson($url)->assertForbidden();
        }

        $this->actingAsUser($this->makeParent($this->students['ali']));
        foreach ($urls as $url) {
            $this->getJson($url)->assertForbidden();
        }
    }
}
