<?php

namespace Tests\Feature\Exam;

use App\Ai\AiToolExecutor;
use App\Ai\AiToolRegistry;
use App\Models\Attendance;
use App\Models\Exam;
use App\Models\User;

/**
 * The AI assistant reads attendance and exam data through the same services as the screens. These tests run every
 * attendance and exam tool against real data (nothing may error), check the numbers, and check who is offered what.
 */
class AiToolsTest extends ExamTestCase
{
    private Exam $exam;

    private AiToolExecutor $ai;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assignSubjects();
        $this->exam = $this->makeExam(Exam::STATUS_OPEN, ['require_comments' => true]);
        $head = $this->actingAsRole('head_teacher');
        foreach ([[$this->math, ['ali' => 90, 'baraka' => 55, 'chausiku' => 20]], [$this->english, ['ali' => 70, 'baraka' => 45, 'chausiku' => 10]]] as [$subject, $marks]) {
            $head->putJson("/api/exams/{$this->exam->id}/marks", [
                'school_class_id' => $this->class->id, 'subject_id' => $subject->id,
                'entries' => collect($marks)->map(fn ($m, $k) => ['student_id' => $this->students[$k]->id, 'marks' => $m])->values()->all(),
            ])->assertOk();
        }

        // Five school days: Ali always there, Baraka late once, Chausiku absent three days of five
        $monday = now()->startOfWeek();
        foreach (range(0, 4) as $i) {
            $day = $monday->copy()->addDays($i)->toDateString();
            foreach (['ali' => 'present', 'baraka' => $i === 1 ? 'late' : 'present', 'chausiku' => $i < 3 ? 'absent' : 'present'] as $key => $status) {
                Attendance::create(['date' => $day, 'school_class_id' => $this->class->id, 'student_id' => $this->students[$key]->id, 'status' => $status]);
            }
        }

        app()->instance('active_school', $this->school);
        $this->ai = new AiToolExecutor(User::factory()->create(['school_id' => $this->school->id]));
    }

    private function monday(): string
    {
        return now()->startOfWeek()->toDateString();
    }

    // ── attendance ───────────────────────────────────────────────────────────

    public function test_attendance_summary_counts_a_late_pupil_as_attending_and_lists_the_days(): void
    {
        $r = $this->ai->execute('get_attendance_summary', ['from_date' => $this->monday(), 'to_date' => now()->startOfWeek()->addDays(4)->toDateString()]);

        $this->assertSame(15, $r['total_records']);
        $this->assertSame(11, $r['present']);
        $this->assertSame(1, $r['late']);
        $this->assertSame(3, $r['absent']);
        $this->assertSame('80%', $r['attendance_rate'], '(present + late) / records');
        $this->assertSame('Darasa la 5', $r['by_class'][0]['class']);
        $this->assertCount(5, $r['by_date']);

        $one = $this->ai->execute('get_attendance_summary', ['from_date' => $this->monday(), 'to_date' => $this->monday(), 'class_name' => 'Darasa la 5']);
        $this->assertSame(3, $one['total_records']);
        $this->assertSame('67%', $one['attendance_rate']);
        $this->assertSame([], $one['by_date'], 'one day has no per-date list');

        $none = $this->ai->execute('get_attendance_summary', ['class_name' => 'Kidato 9']);
        $this->assertStringContainsString('No class found', $none['message']);
    }

    public function test_who_was_absent_and_who_has_low_attendance(): void
    {
        $r = $this->ai->execute('get_attendance_absentees', ['date' => $this->monday()]);
        $this->assertSame(['Chausiku Omari'], array_column($r['absent'], 'name'));
        $this->assertSame([], $r['late']);

        $tuesday = $this->ai->execute('get_attendance_absentees', ['date' => now()->startOfWeek()->addDay()->toDateString()]);
        $this->assertSame(['Baraka Said'], array_column($tuesday['late'], 'name'));

        $low = $this->ai->execute('get_low_attendance_students', ['from_date' => $this->monday(), 'to_date' => now()->startOfWeek()->addDays(4)->toDateString()]);
        $this->assertSame(['Chausiku Omari'], array_column($low['students'], 'name'), 'only the pupil below 80%');
        $this->assertSame('40%', $low['students'][0]['attendance_rate']);

        $strict = $this->ai->execute('get_low_attendance_students', ['from_date' => $this->monday(), 'to_date' => now()->startOfWeek()->addDays(4)->toDateString(), 'below_percent' => 101]);
        $this->assertSame(3, $strict['count']);
        $this->assertSame('Chausiku Omari', $strict['students'][0]['name'], 'weakest first');
    }

    public function test_a_single_pupils_attendance_uses_the_same_rate(): void
    {
        $r = $this->ai->execute('get_student_attendance', ['student_name' => 'Baraka']);
        $this->assertSame(5, $r['total_days_recorded']);
        $this->assertSame('100%', $r['attendance_rate']);
    }

    // ── exams ────────────────────────────────────────────────────────────────

    public function test_exam_tools_report_percentages_the_way_the_results_screen_does(): void
    {
        $list = $this->ai->execute('get_exam_list', ['status' => 'open']);
        $this->assertSame($this->exam->id, $list['exams'][0]['id']);
        $this->assertTrue($list['exams'][0]['comments_required_before_publishing']);
        $this->assertSame(0, $this->ai->execute('get_exam_list', ['status' => 'published'])['count']);

        $summary = $this->ai->execute('get_exam_results_summary', ['exam_id' => $this->exam->id]);
        $this->assertSame(3, $summary['total_students']);
        $this->assertSame('Darasa la 5', $summary['classes'][0]['class']);
        $this->assertEquals(48.33, $summary['classes'][0]['class_average_percent']);   // (80 + 50 + 15) / 3

        $top = $this->ai->execute('get_top_students', ['exam_id' => $this->exam->id, 'limit' => 2]);
        $this->assertSame(['Ali Juma', 'Baraka Said'], array_column($top['top_students'], 'student'));
        $this->assertEquals(80, $top['top_students'][0]['average_percent']);

        $subjects = $this->ai->execute('get_subject_averages', ['exam_id' => $this->exam->id]);
        $this->assertSame('Mathematics', $subjects['subject_averages'][0]['subject'], 'best subject first');
        $this->assertEquals(55, $subjects['subject_averages'][0]['average_percent']);

        $analysis = $this->ai->execute('get_exam_analysis', ['exam_id' => $this->exam->id, 'class_name' => 'Darasa']);
        $this->assertSame('Darasa la 5', $analysis['class']);
        $this->assertSame('Chausiku Omari', $analysis['pupils_needing_support'][0]['name']);
        $this->assertSame('English', $analysis['weakest_subjects'][0]['subject']);

        $history = $this->ai->execute('get_student_exam_history', ['student_name' => 'Ali']);
        $this->assertSame('Ali Juma', $history['student']);
        $this->assertSame($this->exam->name, $history['exams'][0]['exam']);
    }

    public function test_progress_and_comment_status_say_what_is_still_missing(): void
    {
        $progress = $this->ai->execute('get_exam_progress', ['exam_id' => $this->exam->id]);
        $this->assertSame('6 of 6', $progress['marks_entered']);
        $this->assertSame(0, $progress['subjects_waiting']);

        $status = $this->ai->execute('get_exam_comments_status', ['exam_id' => $this->exam->id]);
        $this->assertTrue($status['comments_required_before_publishing']);
        $this->assertFalse($status['all_classes_signed_off']);
        $this->assertStringContainsString('waiting (3 comments missing)', $status['classes'][0]['class_teacher']);
    }

    public function test_an_unknown_exam_or_pupil_gets_a_helpful_answer_not_an_error(): void
    {
        foreach (['get_exam_results_summary', 'get_top_students', 'get_subject_averages', 'get_exam_progress', 'get_exam_analysis', 'get_exam_comments_status'] as $tool) {
            $r = $this->ai->execute($tool, ['exam_id' => 999999]);
            $this->assertArrayHasKey('message', $r, $tool);
            $this->assertArrayNotHasKey('error', $r, $tool);
        }
        $this->assertStringContainsString('No student found', $this->ai->execute('get_student_exam_history', ['student_name' => 'Nobody'])['message']);
    }

    // ── who is offered what ──────────────────────────────────────────────────

    private function names(string $role): array
    {
        $user = User::factory()->create(['school_id' => $this->school->id]);
        $user->assignRole($role);

        return array_column(AiToolRegistry::toolsFor($user), 'name');
    }

    public function test_the_academic_side_gets_exam_tools_accountants_get_attendance_but_not_exams(): void
    {
        $exam = ['get_exam_progress', 'get_exam_analysis', 'get_exam_comments_status', 'get_student_exam_history', 'get_exam_list'];
        $attendance = ['get_attendance_summary', 'get_attendance_absentees', 'get_low_attendance_students', 'get_student_attendance'];

        foreach (['teacher_pri', 'head_teacher', 'academic_sec', 'admin'] as $role) {
            $names = $this->names($role);
            $this->assertSame([], array_diff($exam, $names), "{$role} has the exam tools");
            $this->assertSame([], array_diff($attendance, $names), "{$role} has the attendance tools");
        }

        $accountant = $this->names('accountant');
        $this->assertSame([], array_diff($attendance, $accountant));
        $this->assertSame([], array_intersect($exam, $accountant), 'the exam module is not the accountant\'s');

        $parent = $this->names('parent');
        $this->assertSame([], array_intersect(array_merge($exam, $attendance), $parent));
    }

    public function test_every_tool_that_is_offered_is_wired_to_something(): void
    {
        $user = User::factory()->create(['school_id' => $this->school->id]);
        $user->assignRole('superadmin');

        foreach (AiToolRegistry::toolsFor($user) as $tool) {
            $r = (new AiToolExecutor($user))->execute($tool['name'], []);
            $this->assertStringNotContainsString('Unknown tool', (string) ($r['error'] ?? ''), $tool['name'].' is declared but not wired');
        }
    }

    public function test_the_system_prompt_describes_the_attendance_history_and_hides_exams_from_accountants(): void
    {
        $head = User::factory()->create(['school_id' => $this->school->id]);
        $head->assignRole('head_teacher');
        $prompt = AiToolRegistry::systemPrompt($head, $this->school);
        $this->assertStringContainsString('Attendance history', $prompt);
        $this->assertStringContainsString('Combined results', $prompt);

        $accountant = User::factory()->create(['school_id' => $this->school->id]);
        $accountant->assignRole('accountant');
        $prompt = AiToolRegistry::systemPrompt($accountant, $this->school);
        $this->assertStringContainsString('Attendance history', $prompt);
        $this->assertStringNotContainsString('Combined results', $prompt);
        $this->assertStringContainsString('examination results', $prompt, 'it is listed among the restricted areas');
    }
}
