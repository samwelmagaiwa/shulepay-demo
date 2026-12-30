<?php

namespace Tests\Feature\Exam;

use App\Models\Attendance;
use App\Models\AuditLog;
use App\Models\Exam;
use App\Models\ExamComment;
use App\Models\ExamMarkChange;
use App\Models\ExamResult;
use App\Models\ExamSignoff;
use App\Models\ExamSubmission;
use App\Models\Invoice;
use App\Models\SchoolClass;
use App\Models\SchoolNotification;
use App\Models\Student;
use App\Models\TeacherAssignment;
use App\Models\User;
use App\Services\Exam\ExamDemoSeeder;
use App\Services\Exam\ExamResultsService;
use App\Services\Pdf\ExamReportPdf;
use App\Services\Sms\SmsGatewayInterface;
use Illuminate\Http\UploadedFile;

/**
 * The exam module's depth: marks out of a chosen total, deadline and submit sign-off, the audit trail,
 * progress and reminders, report-card comments / attendance / next term, fee hold, SMS to parents, marks
 * import, analysis and combined results, and the demo data used for presentations.
 */
class ExamDepthTest extends ExamTestCase
{
    private function open(array $overrides = []): Exam
    {
        $this->assignSubjects();

        return $this->makeExam(Exam::STATUS_OPEN, $overrides);
    }

    /** @param  array<string, mixed>  $extra */
    private function save(Exam $exam, string $student, mixed $marks, $subject = null, array $extra = [])
    {
        return $this->putJson("/api/exams/{$exam->id}/marks", [
            'school_class_id' => $this->class->id,
            'subject_id' => ($subject ?? $this->math)->id,
            'entries' => [['student_id' => $this->students[$student]->id, 'marks' => $marks] + $extra],
        ]);
    }

    private function fillAll(Exam $exam, $subject, array $marks = ['ali' => 70, 'baraka' => 55, 'chausiku' => 40])
    {
        return $this->putJson("/api/exams/{$exam->id}/marks", [
            'school_class_id' => $this->class->id,
            'subject_id' => $subject->id,
            'entries' => collect($marks)->map(fn ($m, $key) => ['student_id' => $this->students[$key]->id, 'marks' => $m])->values()->all(),
        ]);
    }

    // ── out of a chosen total ────────────────────────────────────────────────

    public function test_marks_out_of_another_total_are_graded_as_percentages(): void
    {
        $exam = $this->open(['out_of' => 50]);
        $this->actingAsRole('teacher_pri');

        $this->save($exam, 'ali', 45)->assertOk();
        $this->save($exam, 'baraka', 51)->assertUnprocessable()
            ->assertJsonValidationErrors(['entries.0.marks' => 'Row 1: marks cannot be more than 50.']);

        $this->getJson("/api/exams/{$exam->id}/marks?school_class_id={$this->class->id}&subject_id={$this->math->id}")
            ->assertOk()->assertJsonPath('data.out_of', 50)->assertJsonPath('data.students.0.grade', 'A');

        $head = $this->actingAsRole('head_teacher');
        $row = collect($head->getJson("/api/exams/{$exam->id}/class-results?school_class_id={$this->class->id}")->json('data.rows'))
            ->firstWhere('full_name', 'Ali Juma');
        $this->assertEquals(90, $row['cells'][$this->math->id]['marks'], '45 of 50 is 90 percent');
        $this->assertEquals(45, $row['cells'][$this->math->id]['raw']);

        // the total cannot change once marks exist
        $this->putJson("/api/exams/{$exam->id}", [
            'name' => $exam->name, 'type' => 'midterm', 'term_id' => $this->term->id, 'all_classes' => true, 'out_of' => 100,
        ])->assertUnprocessable()->assertJsonPath('code', 'OUT_OF_LOCKED');
    }

    public function test_an_exam_cannot_be_opened_when_none_of_its_classes_has_pupils(): void
    {
        $this->assignSubjects();
        $empty = SchoolClass::create(['school_id' => $this->school->id, 'name' => 'Darasa la 7', 'sort_order' => 7]);
        $this->assignSubjects($empty);
        $exam = $this->makeExam(Exam::STATUS_DRAFT, ['all_classes' => false]);
        $exam->classes()->sync([$empty->id]);

        $this->actingAsRole('head_teacher');
        $this->postJson("/api/exams/{$exam->id}/open")->assertUnprocessable()->assertJsonPath('code', 'EXAM_NO_PUPILS');

        $exam->classes()->sync([$empty->id, $this->class->id]);
        $this->postJson("/api/exams/{$exam->id}/open")->assertOk();
    }

    // ── deadline, submit, reopen ─────────────────────────────────────────────

    public function test_a_classroom_teacher_cannot_enter_marks_after_the_deadline_but_a_head_can(): void
    {
        $exam = $this->open(['marks_deadline' => now()->subDay()->toDateString()]);

        $this->actingAsRole('teacher_pri');
        $this->save($exam, 'ali', 70)->assertForbidden()->assertJsonPath('code', 'MARKS_DEADLINE_PASSED');

        $this->actingAsRole('head_teacher');
        $this->save($exam, 'ali', 70)->assertOk();

        // the deadline day itself is still open
        $today = $this->open(['name' => 'Today deadline', 'marks_deadline' => now()->toDateString()]);
        $this->actingAsRole('teacher_pri');
        $this->save($today, 'ali', 70)->assertOk();
    }

    public function test_submitting_locks_the_marks_for_the_teacher_and_a_head_can_reopen_them(): void
    {
        $exam = $this->open();
        $this->actingAsRole('teacher_pri');

        $this->save($exam, 'ali', 70)->assertOk();
        $submit = fn () => $this->postJson("/api/exams/{$exam->id}/marks/submit", ['school_class_id' => $this->class->id, 'subject_id' => $this->math->id]);
        $submit()->assertUnprocessable()->assertJsonPath('code', 'SUBMIT_INCOMPLETE');

        $this->fillAll($exam, $this->math)->assertOk();
        $submit()->assertOk()->assertJsonPath('data.submitted', true);

        $this->save($exam, 'ali', 71)->assertForbidden()->assertJsonPath('code', 'MARKS_SUBMITTED');
        $this->getJson("/api/exams/{$exam->id}/marks?school_class_id={$this->class->id}&subject_id={$this->math->id}")
            ->assertJsonPath('data.editable', false)->assertJsonPath('data.submitted', true);

        $reopen = fn () => $this->postJson("/api/exams/{$exam->id}/marks/reopen", ['school_class_id' => $this->class->id, 'subject_id' => $this->math->id]);
        $reopen()->assertForbidden(); // a classroom teacher cannot reopen their own marks

        $this->actingAsRole('head_teacher');
        $this->save($exam, 'ali', 72)->assertOk(); // a head can still correct submitted marks
        $reopen()->assertOk()->assertJsonPath('data.submitted', false);
        $reopen()->assertStatus(409)->assertJsonPath('code', 'NOT_SUBMITTED');

        $this->actingAsRole('teacher_pri');
        $this->save($exam, 'ali', 73)->assertOk();
        $this->assertSame(0, ExamSubmission::count());
    }

    // ── audit trail ──────────────────────────────────────────────────────────

    public function test_every_change_to_a_mark_is_recorded_and_only_managers_can_read_the_trail(): void
    {
        $exam = $this->open();
        $teacher = $this->actingAsRole('teacher_pri');

        $this->save($exam, 'ali', 50)->assertOk();
        $this->save($exam, 'ali', 50)->assertOk();            // unchanged: no new row
        $this->save($exam, 'ali', 60)->assertOk();
        $this->save($exam, 'ali', null, null, ['absent' => true])->assertOk();

        $this->assertSame(3, ExamMarkChange::count());

        $teacher->getJson("/api/exams/{$exam->id}/mark-changes")->assertForbidden();

        $trail = $this->actingAsRole('head_teacher')->getJson("/api/exams/{$exam->id}/mark-changes")->assertOk()->json('data');
        $this->assertCount(3, $trail);
        $newest = $trail[0];
        $this->assertSame('Ali Juma', $newest['student']);
        $this->assertEquals(60, $newest['old_marks']);
        $this->assertTrue($newest['new_absent']);
        $this->assertNotEmpty($newest['changed_by']);
    }

    // ── progress and reminders ───────────────────────────────────────────────

    public function test_progress_shows_what_is_missing_and_a_reminder_reaches_the_teacher(): void
    {
        $exam = $this->open();
        $this->actingAsRole('teacher_pri');
        $this->fillAll($exam, $this->math)->assertOk();
        $this->save($exam, 'ali', 80, $this->english)->assertOk();

        $head = $this->actingAsRole('head_teacher');
        $grid = $head->getJson("/api/exams/{$exam->id}/progress")->assertOk()->json('data');

        $this->assertSame(4, $grid['entered']);
        $this->assertSame(6, $grid['total']);
        $subjects = collect($grid['classes'][0]['subjects'])->keyBy('name');
        $this->assertTrue($subjects['Mathematics']['complete']);
        $this->assertFalse($subjects['English']['complete']);
        $this->assertSame('teacher_pri', $subjects['English']['teachers'][0]['role']);

        $this->postJson("/api/exams/{$exam->id}/remind")->assertOk()->assertJsonPath('sent', 1);
        $notice = SchoolNotification::where('type', 'exam_marks_reminder')->firstOrFail();
        $this->assertSame('teacher_pri', $notice->recipient_role);
        $this->assertStringContainsString('English', $notice->body);

        // nothing to remind about once everything is in
        $this->fillAll($exam, $this->english)->assertOk();
        $this->postJson("/api/exams/{$exam->id}/remind")->assertOk()->assertJsonPath('sent', 0);
    }

    // ── report card extras ───────────────────────────────────────────────────

    public function test_comments_split_between_class_teacher_and_head_and_show_on_the_card(): void
    {
        $exam = $this->open(['next_term_opens' => '2027-01-11']);
        $this->actingAsRole('head_teacher');
        $this->fillAll($exam, $this->math)->assertOk();
        $ali = $this->students['ali']->id;
        $put = fn (array $entry) => $this->putJson("/api/exams/{$exam->id}/comments", ['school_class_id' => $this->class->id, 'entries' => [['student_id' => $ali] + $entry]]);

        $this->actingAsRole('teacher_pri');
        $put(['teacher_comment' => 'Hardworking pupil.', 'head_comment' => 'Sneaky edit'])->assertOk();
        $this->assertNull(ExamComment::first()->head_comment, 'a classroom teacher cannot write the head comment');

        $this->actingAsRole('head_teacher');
        $put(['teacher_comment' => 'Hardworking pupil.', 'head_comment' => 'Well done.'])->assertOk();
        $put(['teacher_comment' => str_repeat('x', 501)])->assertUnprocessable();

        $card = $this->getJson("/api/exams/{$exam->id}/students/{$ali}/report-card")->assertOk()->json('data');
        $this->assertSame('Hardworking pupil.', $card['comments']['teacher']);
        $this->assertSame('Well done.', $card['comments']['head']);
        $this->assertSame('2027-01-11', $card['exam']['next_term_opens']);

        // blank both and the row disappears
        $put(['teacher_comment' => '', 'head_comment' => ''])->assertOk();
        $this->assertSame(0, ExamComment::count());

        // published results are locked
        $this->fillAll($exam, $this->english)->assertOk();
        $this->postJson("/api/exams/{$exam->id}/publish")->assertOk();
        $put(['teacher_comment' => 'Too late'])->assertStatus(409);
    }

    public function test_the_report_card_summarises_attendance_for_the_term(): void
    {
        $exam = $this->open();
        $this->actingAsRole('head_teacher');
        $this->fillAll($exam, $this->math);
        $ali = $this->students['ali'];

        foreach (range(0, 9) as $i) {
            Attendance::create([
                'date' => $this->term->start_date->copy()->addDays($i)->toDateString(),
                'school_class_id' => $this->class->id, 'student_id' => $ali->id, 'status' => $i < 8 ? 'present' : 'absent',
            ]);
        }

        $card = $this->actingAsRole('head_teacher')->getJson("/api/exams/{$exam->id}/students/{$ali->id}/report-card")->assertOk()->json('data');
        $this->assertSame(['days' => 10, 'present' => 8, 'late' => 0, 'absent' => 2, 'percent' => 80], $card['attendance']);

        $baraka = $this->students['baraka']->id;
        $this->assertNull($this->getJson("/api/exams/{$exam->id}/students/{$baraka}/report-card")->json('data.attendance'), 'no attendance recorded');

        $this->get("/api/exams/{$exam->id}/students/{$ali->id}/report-card/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    // ── publishing: reason, fee hold, SMS ────────────────────────────────────

    private function completeExam(array $overrides = []): Exam
    {
        $exam = $this->open($overrides);
        $this->actingAsRole('head_teacher');
        $this->fillAll($exam, $this->math);
        $this->fillAll($exam, $this->english, ['ali' => 60, 'baraka' => 50, 'chausiku' => 45]);

        return $exam;
    }

    public function test_unpublishing_needs_a_reason_and_leaves_an_audit_entry(): void
    {
        $exam = $this->completeExam();
        $this->actingAsRole('head_teacher');
        $this->postJson("/api/exams/{$exam->id}/publish")->assertOk();

        $this->postJson("/api/exams/{$exam->id}/unpublish", ['reason' => 'abc'])->assertUnprocessable();
        $this->postJson("/api/exams/{$exam->id}/unpublish", ['reason' => 'A wrong mark was found in Mathematics'])->assertOk();

        $entry = AuditLog::where('action', 'exam_unpublished')->firstOrFail();
        $this->assertSame('A wrong mark was found in Mathematics', $entry->after['reason']);
    }

    public function test_results_are_held_back_from_parents_with_unpaid_fees_when_the_exam_says_so(): void
    {
        $exam = $this->completeExam(['hold_for_fees' => true]);
        $this->actingAsRole('head_teacher');
        $this->postJson("/api/exams/{$exam->id}/publish")->assertOk();

        Invoice::create([
            'school_id' => $this->school->id, 'student_id' => $this->students['ali']->id, 'term_id' => $this->term->id,
            'academic_year_id' => $this->year->id, 'invoice_number' => 'INV-HOLD', 'total_amount_cents' => 100000,
            'discount_cents' => 0, 'arrears_cents' => 0, 'status' => 'unpaid', 'generated_at' => now(), 'generated_by' => User::factory()->create(['school_id' => $this->school->id])->id,
        ]);

        $owing = $this->makeParent($this->students['ali']);
        $this->actingAsUser($owing);
        $list = $this->getJson("/api/parent/exam-results?student_id={$this->students['ali']->id}")->assertOk()->json('data');
        $this->assertTrue($list[0]['held']);
        $this->getJson("/api/parent/exam-results/{$exam->id}?student_id={$this->students['ali']->id}")->assertForbidden();
        $this->get("/api/parent/exam-results/{$exam->id}/pdf?student_id={$this->students['ali']->id}")->assertForbidden();

        // a child with nothing owed sees the results as usual
        $clear = $this->makeParent($this->students['baraka']);
        $this->actingAsUser($clear);
        $this->getJson("/api/parent/exam-results/{$exam->id}?student_id={$this->students['baraka']->id}")->assertOk();
        $this->assertFalse($this->getJson("/api/parent/exam-results?student_id={$this->students['baraka']->id}")->json('data.0.held'));
    }

    public function test_publishing_can_text_the_parents_and_says_how_many(): void
    {
        $sent = new \ArrayObject;
        $this->app->bind(SmsGatewayInterface::class, fn () => new class($sent) implements SmsGatewayInterface
        {
            public function __construct(private \ArrayObject $sent) {}

            public function send(string $to, string $message): bool
            {
                $this->sent[] = [$to, $message];

                return true;
            }
        });

        $exam = $this->completeExam();
        $this->makeParent($this->students['ali'], $this->students['baraka']);
        $this->actingAsRole('head_teacher');

        $this->postJson("/api/exams/{$exam->id}/publish", ['sms_parents' => true])->assertOk()->assertJsonPath('sms_sent', 2);
        $this->assertCount(2, $sent);
        $this->assertStringContainsString('Term 1 Mid-term', $sent[0][1]);

        // without the switch nobody is texted
        $before = count($sent);
        $second = $this->completeExam(['name' => 'Second exam']);
        $this->postJson("/api/exams/{$second->id}/publish")->assertOk()->assertJsonPath('sms_sent', 0);
        $this->assertCount($before, $sent);
    }

    // ── spreadsheet in and out ───────────────────────────────────────────────

    public function test_marks_can_be_imported_from_a_sheet_and_a_bad_sheet_saves_nothing(): void
    {
        $exam = $this->open();
        $this->actingAsRole('teacher_pri');
        $url = "/api/exams/{$exam->id}/marks/import";
        $target = ['school_class_id' => $this->class->id, 'subject_id' => $this->math->id];

        $template = $this->get("/api/exams/{$exam->id}/marks/template?school_class_id={$this->class->id}&subject_id={$this->math->id}")->assertOk();
        $this->assertStringContainsString('admission_number,student_name,marks,absent', $template->getContent());
        $this->assertStringContainsString('Chausiku Omari', $template->getContent());

        $bad = UploadedFile::fake()->createWithContent('bad.csv', "admission_number,student_name,marks,absent\nMSG-ALI,Ali Juma,70,\nNOPE-1,Ghost,50,\nMSG-BAR,Baraka Said,abc,\n");
        $this->post($url, $target + ['file' => $bad], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('code', 'IMPORT_PROBLEMS')->assertJsonCount(2, 'details.problems');
        $this->assertSame(0, ExamResult::count(), 'a file with problems saves nothing');

        $good = UploadedFile::fake()->createWithContent('marks.csv', "admission_number,student_name,marks,absent\nMSG-ALI,Ali Juma,70,\nMSG-BAR,Baraka Said,,yes\nMSG-CHA,Chausiku Omari,,\n");
        $this->post($url, $target + ['file' => $good], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('saved', 2);

        $rows = ExamResult::orderBy('student_id')->get();
        $this->assertCount(2, $rows);
        $this->assertEquals(70, $rows[0]->marks);
        $this->assertTrue((bool) $rows[1]->is_absent);

        // not a marks sheet at all
        $wrong = UploadedFile::fake()->createWithContent('other.csv', "name,phone\nAli,0700\n");
        $this->post($url, $target + ['file' => $wrong], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonPath('code', 'IMPORT_HEADER');
    }

    // ── analysis, combined, history ──────────────────────────────────────────

    public function test_analysis_combined_results_and_a_pupils_history(): void
    {
        $first = $this->open(['name' => 'Mid-term', 'start_date' => '2026-02-01']);
        $this->actingAsRole('head_teacher');
        $this->fillAll($first, $this->math, ['ali' => 80, 'baraka' => 50, 'chausiku' => 30]);
        $this->fillAll($first, $this->english, ['ali' => 60, 'baraka' => 40, 'chausiku' => 20]);
        $second = $this->makeExam(Exam::STATUS_OPEN, ['name' => 'Terminal', 'start_date' => '2026-04-01']);
        $this->fillAll($second, $this->math, ['ali' => 90, 'baraka' => 60, 'chausiku' => 18]);
        $this->fillAll($second, $this->english, ['ali' => 70, 'baraka' => 50, 'chausiku' => 12]);

        $analysis = $this->getJson("/api/exams/{$second->id}/analysis?school_class_id={$this->class->id}")->assertOk()->json('data');
        $this->assertCount(2, $analysis['subjects']);
        $this->assertSame('Ali Juma', $analysis['top'][0]['full_name']);
        $this->assertSame('Chausiku Omari', $analysis['weakest'][0]['full_name']);
        $this->assertCount(2, $analysis['trend'], 'both exams of the year appear in the trend');
        $this->assertEquals(67, $analysis['overall']['pass_rate'], 'one pupil averages below the pass mark (D starts at 21)');

        $combined = $this->getJson('/api/exams/combined?school_class_id='.$this->class->id
            .'&exams[0][id]='.$first->id.'&exams[0][weight]=40&exams[1][id]='.$second->id.'&exams[1][weight]=60')->assertOk()->json('data');
        $ali = collect($combined['rows'])->firstWhere('full_name', 'Ali Juma');
        $this->assertEquals(86, $ali['cells'][$this->math->id]['marks']);   // 0.4*80 + 0.6*90
        $this->assertEquals(76, $ali['average']);                            // (86 + 66) / 2
        $this->assertSame(1, $ali['position']);

        $this->getJson('/api/exams/combined?school_class_id='.$this->class->id
            .'&exams[0][id]='.$first->id.'&exams[0][weight]=40&exams[1][id]='.$second->id.'&exams[1][weight]=50')
            ->assertUnprocessable()->assertJsonPath('code', 'BAD_WEIGHTS');

        $history = $this->getJson("/api/students/{$this->students['ali']->id}/exam-history")->assertOk()->json('data.history');
        $this->assertSame(['Mid-term', 'Terminal'], array_column($history, 'name'));
        $this->assertEquals(80, $history[1]['average']);
    }

    // ── set-up readiness ─────────────────────────────────────────────────────

    public function test_the_teacher_step_is_recommended_but_never_blocks_exam_creation(): void
    {
        $this->assignSubjects();
        $teacher = User::factory()->create(['school_id' => $this->school->id]);
        $teacher->assignRole('teacher_pri');

        $head = $this->actingAsRole('head_teacher');
        $data = $head->getJson('/api/exams/readiness')->assertOk()->json('data');
        $this->assertTrue($data['ready'], 'the core steps are done, so exams can be created');
        $this->assertFalse($data['complete'], 'but a classroom teacher has no assignment yet');
        $this->assertSame('teachers', $data['next']);

        TeacherAssignment::create(['user_id' => $teacher->id, 'school_class_id' => $this->class->id, 'subject_id' => $this->math->id]);
        $data = $this->getJson('/api/exams/readiness')->json('data');
        $this->assertTrue($data['complete']);
        $this->assertNull($data['next']);
    }

    // ── division, language ───────────────────────────────────────────────────

    public function test_division_is_worked_out_for_secondary_schools_only(): void
    {
        $results = app(ExamResultsService::class);

        app()->instance('active_school', $this->otherSchool); // secondary
        $this->assertSame('I', $results->division([1, 1, 2, 2, 3, 3, 4, 5])['code']);   // best seven = 16
        $this->assertSame('II', $results->division([3, 3, 3, 3, 3, 3, 3])['code']);      // 21
        $this->assertSame('IV', $results->division([5, 5, 5, 5, 5, 5, 3])['code']);      // 33
        $this->assertSame('0', $results->division([5, 5, 5, 5, 5, 5, 5])['code']);       // 35
        $this->assertNull($results->division([1, 1, 1, 1, 1, 1]), 'fewer than seven subjects has no division');

        app()->instance('active_school', $this->school); // primary
        $this->assertNull($results->division([1, 1, 1, 1, 1, 1, 1, 1]));
    }

    public function test_messages_follow_the_language_of_the_request(): void
    {
        $exam = $this->open();
        $this->actingAsRole('teacher_pri');
        $this->fillAll($exam, $this->math);

        $this->withHeader('X-Locale', 'sw');
        $swahili = $this->postJson("/api/exams/{$exam->id}/marks/submit", ['school_class_id' => $this->class->id, 'subject_id' => $this->english->id]);
        $swahili->assertUnprocessable();
        $this->assertStringContainsString('Ingiza kila alama', $swahili->json('message'));

        $this->withHeader('X-Locale', 'en');
        $this->assertStringContainsString('Enter every mark', $this->postJson("/api/exams/{$exam->id}/marks/submit", ['school_class_id' => $this->class->id, 'subject_id' => $this->english->id])->json('message'));
    }

    // ── group comments and sign-off ──────────────────────────────────────────

    public function test_comment_bands_start_with_three_defaults_and_can_be_edited_by_a_manager_only(): void
    {
        $this->actingAsRole('teacher_pri');
        $bands = $this->getJson('/api/exam-comment-bands')->assertOk()->json('data');
        $this->assertSame([0, 40, 70], array_column($bands, 'from'));
        $this->assertSame([39, 69, 100], array_column($bands, 'to'));
        $this->assertStringContainsString('Pull up your socks', $bands[0]['head']);
        $this->assertFalse($bands[0]['custom']);

        $new = [['from' => 0, 'teacher' => 'Low T', 'head' => 'Low H'], ['from' => 50, 'teacher' => 'High T', 'head' => 'High H']];
        $this->putJson('/api/exam-comment-bands', ['bands' => $new])->assertForbidden();

        $this->actingAsRole('head_teacher');
        $this->putJson('/api/exam-comment-bands', ['bands' => $new])->assertOk();
        $saved = $this->getJson('/api/exam-comment-bands')->json('data');
        $this->assertSame([0, 50], array_column($saved, 'from'));
        $this->assertSame([49, 100], array_column($saved, 'to'));
        $this->assertTrue($saved[0]['custom']);

        // a band set that does not start at 0, repeats a start, or leaves a comment empty is refused
        foreach ([
            [['from' => 10, 'teacher' => 'a', 'head' => 'b']],
            [['from' => 0, 'teacher' => 'a', 'head' => 'b'], ['from' => 0, 'teacher' => 'c', 'head' => 'd']],
            [['from' => 0, 'teacher' => 'a', 'head' => '']],
        ] as $bad) {
            $this->putJson('/api/exam-comment-bands', ['bands' => $bad])->assertUnprocessable();
        }
    }

    public function test_one_click_fills_every_pupil_by_their_band_and_keeps_what_was_written(): void
    {
        $exam = $this->completeExam();   // ali ~65, baraka ~52, chausiku ~42 -> bands: mid, mid, mid; use known averages below
        $ali = $this->students['ali']->id;
        // Marks: ali 70/60 = 65, baraka 55/50 = 52.5, chausiku 40/45 = 42.5 -> all in the 40-69 band. Make one low and one high.
        $this->fillAll($exam, $this->math, ['ali' => 90, 'baraka' => 55, 'chausiku' => 10]);
        $this->fillAll($exam, $this->english, ['ali' => 80, 'baraka' => 50, 'chausiku' => 20]);

        $this->putJson("/api/exams/{$exam->id}/comments", ['school_class_id' => $this->class->id, 'entries' => [
            ['student_id' => $this->students['baraka']->id, 'teacher_comment' => 'Written by hand'],
        ]])->assertOk();

        $bands = $this->getJson('/api/exam-comment-bands')->json('data');
        $result = $this->postJson("/api/exams/{$exam->id}/comments/apply", ['role' => 'teacher', 'school_class_id' => $this->class->id])
            ->assertOk()->json('data');
        $this->assertSame(2, $result['applied']);
        $this->assertSame(1, $result['kept'], 'the hand-written comment stays unless overwrite is asked for');
        $this->assertSame([0 => 1, 40 => 0, 70 => 1], $result['by_band']);

        $this->assertSame($bands[2]['teacher'], ExamComment::where('student_id', $ali)->value('teacher_comment'));
        $this->assertSame($bands[0]['teacher'], ExamComment::where('student_id', $this->students['chausiku']->id)->value('teacher_comment'));
        $this->assertSame('Written by hand', ExamComment::where('student_id', $this->students['baraka']->id)->value('teacher_comment'));

        $this->postJson("/api/exams/{$exam->id}/comments/apply", ['role' => 'teacher', 'school_class_id' => $this->class->id, 'overwrite' => true])
            ->assertOk()->assertJsonPath('data.applied', 3);
        $this->assertSame($bands[1]['teacher'], ExamComment::where('student_id', $this->students['baraka']->id)->value('teacher_comment'));

        // the head's comments are a separate field
        $this->postJson("/api/exams/{$exam->id}/comments/apply", ['role' => 'head'])->assertOk()->assertJsonPath('data.applied', 3);
        $this->assertSame($bands[0]['head'], ExamComment::where('student_id', $this->students['chausiku']->id)->value('head_comment'));
    }

    public function test_class_teacher_submits_then_the_head_approves_and_only_then_can_it_be_published(): void
    {
        $exam = $this->completeExam(['require_comments' => true]);
        $head = $this->actingAsRole('head_teacher');
        $teacher = $this->actingAsRole('teacher_pri');
        $target = ['school_class_id' => $this->class->id];

        // the head cannot publish: nothing has been commented or signed
        $head = $this->actingAsRole('head_teacher');
        $this->postJson("/api/exams/{$exam->id}/publish")->assertUnprocessable()->assertJsonPath('code', 'COMMENTS_PENDING')
            ->assertJsonPath('details.classes.0.waiting_for', 'teacher');
        $this->getJson("/api/exams/{$exam->id}")->assertJsonPath('can_publish', false);

        // the class teacher: cannot submit with comments missing, cannot write the head's, can group-fill their own
        $this->actingAsRole('teacher_pri');
        $this->postJson("/api/exams/{$exam->id}/comments/submit", $target + ['stage' => 'teacher'])->assertUnprocessable()->assertJsonPath('code', 'COMMENTS_MISSING');
        $this->postJson("/api/exams/{$exam->id}/comments/apply", ['role' => 'head', 'school_class_id' => $this->class->id])->assertForbidden();
        $this->postJson("/api/exams/{$exam->id}/comments/apply", ['role' => 'teacher'])->assertUnprocessable();   // a teacher must name a class
        $this->postJson("/api/exams/{$exam->id}/comments/apply", ['role' => 'teacher'] + $target)->assertOk();
        $this->postJson("/api/exams/{$exam->id}/comments/submit", $target + ['stage' => 'head'])->assertForbidden();
        $this->postJson("/api/exams/{$exam->id}/comments/submit", $target + ['stage' => 'teacher'])->assertOk();

        // once submitted the class teacher can no longer change them
        $this->putJson("/api/exams/{$exam->id}/comments", $target + ['entries' => [['student_id' => $this->students['ali']->id, 'teacher_comment' => 'Late edit']]])
            ->assertForbidden()->assertJsonPath('code', 'COMMENTS_SUBMITTED');
        $this->postJson("/api/exams/{$exam->id}/comments/reopen", $target + ['stage' => 'teacher'])->assertForbidden();

        // the head cannot approve with their own comments missing, then can
        $this->actingAsRole('head_teacher');
        $this->postJson("/api/exams/{$exam->id}/comments/submit", $target + ['stage' => 'head'])->assertUnprocessable()->assertJsonPath('code', 'COMMENTS_MISSING');
        $this->postJson("/api/exams/{$exam->id}/comments/apply", ['role' => 'head'])->assertOk();
        $this->postJson("/api/exams/{$exam->id}/publish")->assertUnprocessable()->assertJsonPath('details.classes.0.waiting_for', 'head');
        $this->postJson("/api/exams/{$exam->id}/comments/submit", $target + ['stage' => 'head'])->assertOk();

        $status = $this->getJson("/api/exams/{$exam->id}/comments/status")->assertOk()->json('data');
        $this->assertTrue($status['complete']);
        $this->assertNotNull($status['classes'][0]['head_signed']['by']);
        $this->getJson("/api/exams/{$exam->id}")->assertJsonPath('can_publish', true);
        $this->postJson("/api/exams/{$exam->id}/publish")->assertOk();

        // a head can take the class teacher's sign-off back (which also withdraws the approval)
        $this->postJson("/api/exams/{$exam->id}/unpublish", ['reason' => 'Correct a comment'])->assertOk();
        $this->postJson("/api/exams/{$exam->id}/comments/reopen", $target + ['stage' => 'teacher'])->assertOk();
        $this->assertSame(0, ExamSignoff::count());
        $this->postJson("/api/exams/{$exam->id}/comments/reopen", $target + ['stage' => 'head'])->assertStatus(409)->assertJsonPath('code', 'NOT_SIGNED');
    }

    public function test_the_head_stage_needs_the_class_teacher_first_and_exams_without_the_rule_publish_as_before(): void
    {
        $exam = $this->completeExam(['require_comments' => true]);
        $this->actingAsRole('head_teacher');
        $this->postJson("/api/exams/{$exam->id}/comments/apply", ['role' => 'head'])->assertOk();
        $this->postJson("/api/exams/{$exam->id}/comments/submit", ['school_class_id' => $this->class->id, 'stage' => 'head'])
            ->assertStatus(409)->assertJsonPath('code', 'TEACHER_STAGE_FIRST');

        $plain = $this->completeExam(['name' => 'No comment rule']);
        $this->actingAsRole('head_teacher');
        $this->postJson("/api/exams/{$plain->id}/publish")->assertOk();
    }

    // ── printing report cards: the whole class, a chosen batch, or one pupil ──

    public function test_report_cards_print_for_the_whole_class_a_chosen_batch_or_one_pupil(): void
    {
        $captured = new \ArrayObject;
        $this->app->instance(ExamReportPdf::class, new class($captured) extends ExamReportPdf
        {
            public function __construct(private \ArrayObject $captured) {}

            public function reportCards(array $cards): string
            {
                $this->captured['names'] = array_column(array_column($cards, 'student'), 'full_name');

                return '%PDF-batch';
            }
        });

        $exam = $this->completeExam();
        $url = "/api/exams/{$exam->id}/report-cards/pdf?school_class_id={$this->class->id}";

        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(['Ali Juma', 'Baraka Said', 'Chausiku Omari'], $captured['names'], 'no selection prints everyone, alphabetically');

        $pick = fn (array $keys) => '&'.http_build_query(['student_ids' => array_map(fn ($k) => $this->students[$k]->id, $keys)]);
        $this->get($url.$pick(['chausiku', 'ali']))->assertOk();
        $this->assertSame(['Ali Juma', 'Chausiku Omari'], $captured['names'], 'a batch prints only the chosen pupils');

        $this->get($url.$pick(['baraka']))->assertOk();
        $this->assertSame(['Baraka Said'], $captured['names']);

        // ids that are not in the class print nothing, and say so
        $this->get($url.'&student_ids[]=999999')->assertUnprocessable();

        // one pupil's own card is a separate document
        $this->get("/api/exams/{$exam->id}/students/{$this->students['ali']->id}/report-card/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    // ── presentation data ────────────────────────────────────────────────────

    public function test_the_demo_data_is_believable_complete_and_safe_to_run_twice(): void
    {
        app()->instance('active_school', $this->school);
        $made = app(ExamDemoSeeder::class)->run($this->school);

        $this->assertSame(4, $made['exams']);
        $this->assertGreaterThan(30, Student::count());
        $this->assertGreaterThan(5000, Attendance::count());
        $this->assertGreaterThan(0, TeacherAssignment::count());

        $exams = Exam::all()->keyBy('name');
        $this->assertSame('published', $exams['Term 1 Terminal Exam']->status);
        $this->assertSame('published', $exams['Term 2 Mid-term Test']->status);
        $this->assertSame('open', $exams['Term 2 Terminal Exam']->status);
        $this->assertSame('draft', $exams['Weekly Test — Hisabati']->status);
        $this->assertSame(50, $exams['Weekly Test — Hisabati']->out_of);
        $this->assertNotEmpty($exams['Term 1 Terminal Exam']->grading_snapshot);

        // the exam still being marked is partly done: some subjects complete and submitted, some not
        $results = app(ExamResultsService::class);
        $open = $exams['Term 2 Terminal Exam'];
        $completeness = $results->completeness($open);
        $this->assertGreaterThan(0, $completeness['missing']);
        $this->assertGreaterThan(0, $completeness['entered']);
        $this->assertGreaterThan(0, ExamSubmission::where('exam_id', $open->id)->count());
        $this->assertNotNull($open->marks_deadline);
        $this->assertTrue((bool) $open->require_comments);
        $this->assertSame(1, ExamSignoff::where('exam_id', $open->id)->where('stage', 'teacher')->count(), 'one class has its teacher comments in, the head has not approved');
        $this->assertSame(0, ExamSignoff::where('exam_id', $open->id)->where('stage', 'head')->count());

        // published exams have comments, absentees and a spread of grades
        $published = $exams['Term 2 Mid-term Test'];
        $this->assertGreaterThan(20, ExamComment::where('exam_id', $published->id)->count());
        $this->assertSame(2 * 3, ExamSignoff::where('exam_id', $published->id)->count(), 'three classes, each signed by the class teacher and the head');
        $this->assertGreaterThan(0, ExamResult::where('exam_id', $published->id)->where('is_absent', true)->count());
        $grades = ExamResult::where('exam_id', $published->id)->whereNotNull('grade')->pluck('grade')->unique();
        $this->assertGreaterThanOrEqual(3, $grades->count(), 'marks should spread over several grades');

        // everything the screens read works on this data
        $head = User::where('email', 'like', 'head.msingi@%')->firstOrFail();
        $this->actingAsUser($head);
        $class = $this->class;
        $this->getJson("/api/exams/{$open->id}/progress")->assertOk();
        $this->getJson("/api/exams/{$published->id}/analysis?school_class_id={$class->id}")->assertOk()->assertJsonPath('data.overall.ranked', 12);
        $this->get("/api/exams/{$published->id}/report-cards/pdf?school_class_id={$class->id}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $card = $this->getJson("/api/exams/{$published->id}/students/{$this->students['ali']->id}/report-card")->assertOk()->json('data');
        $this->assertNotNull($card['attendance']);
        $this->assertNotEmpty($card['comments']['teacher']);

        // guardians created for the demo can never be texted
        $this->assertSame(0, \DB::table('guardian_student')->where('receives_sms', true)->where('is_primary', true)->count());

        // running it again adds nothing
        $again = app(ExamDemoSeeder::class)->run($this->school);
        $this->assertSame(0, $again['exams']);
        $this->assertSame(0, $again['students']);
        $this->assertSame(4, Exam::count());
    }

    public function test_a_secondary_school_demo_shows_divisions(): void
    {
        app()->instance('active_school', $this->otherSchool);
        app(ExamDemoSeeder::class)->run($this->otherSchool);

        $exam = Exam::where('name', 'Term 2 Mid-term Test')->firstOrFail();
        $class = SchoolClass::where('school_id', $this->otherSchool->id)->where('name', 'Form 3')->firstOrFail();
        $rows = app(ExamResultsService::class)->classResults($exam, $class)['rows'];

        $this->assertCount(12, $rows);
        $codes = collect($rows)->pluck('division.code')->filter()->unique();
        $this->assertGreaterThanOrEqual(2, $codes->count(), 'a class of pupils should land in more than one division');
        $this->assertTrue(collect($rows)->every(fn ($r) => $r['total_points'] !== null));
    }
}
