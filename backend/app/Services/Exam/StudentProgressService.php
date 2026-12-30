<?php

namespace App\Services\Exam;

use App\Models\Exam;
use App\Models\ExamResult;
use App\Models\Student;
use App\Models\Subject;
use Illuminate\Support\Collection;

/**
 * How one pupil's marks moved from exam to exam, subject by subject, so a parent can
 * see that a subject failed in Term 1 was passed in Term 2.
 *
 * Reads only the pupil's OWN marks of exams that are published and not held back for
 * fees, and never anything about classmates. Marks are compared as percentages of each
 * exam's total, graded on the scale frozen when that exam was published. It reads the
 * stored results directly, so it keeps working after the pupil moves to another class.
 */
class StudentProgressService
{
    /** Marks must move by at least this many percentage points to count as up or down. */
    private const STEADY_BAND = 2.0;

    public function __construct(
        private readonly ExamResultsService $results,
        private readonly ExamAnalysisService $analysis,
        private readonly GradingService $grading,
    ) {}

    /**
     * @return array{exams: array<int, array>, subjects: array<int, array>, overall: array|null}
     */
    public function forStudent(Student $student, int $limit = 12): array
    {
        $exams = $this->visibleExams($student)->take(-$limit)->values();

        $stored = ExamResult::query()
            ->whereIn('exam_id', $exams->pluck('id'))
            ->where('student_id', $student->id)
            ->get()
            ->groupBy('exam_id');

        $subjects = Subject::query()
            ->whereIn('id', $stored->flatten(1)->pluck('subject_id')->unique())
            ->orderBy('name')
            ->get();

        $columns = $exams->map(fn (Exam $exam) => $this->column($exam, $stored->get($exam->id, collect())))->values();

        $rows = $subjects->map(fn (Subject $subject) => $this->subjectRow($subject, $columns))
            ->filter(fn (array $row) => collect($row['cells'])->filter()->isNotEmpty())
            ->values();

        return [
            'exams' => $columns->map(fn (array $c) => collect($c)->except('cells')->all())->all(),
            'subjects' => $rows->all(),
            'overall' => $this->movement($columns->pluck('average')->all(), null),
        ];
    }

    /** Published exams the pupil sat, oldest first, leaving out any held back for unpaid fees. */
    private function visibleExams(Student $student): Collection
    {
        $heldByYear = [];

        return Exam::query()
            ->with(['term.academicYear', 'academicYear'])
            ->where('status', Exam::STATUS_PUBLISHED)
            ->whereHas('results', fn ($q) => $q->where('student_id', $student->id))
            ->get()
            ->reject(function (Exam $exam) use ($student, &$heldByYear) {
                if (! $exam->hold_for_fees) {
                    return false;
                }

                return $heldByYear[$exam->academic_year_id] ??= $this->results->feesFor($exam, $student->id)['hold'];
            })
            ->sortBy(fn (Exam $exam) => [
                (string) $exam->term?->academicYear?->start_date?->toDateString(),
                (string) $exam->term?->start_date?->toDateString(),
                (string) ($exam->start_date?->toDateString() ?? $exam->published_at?->toDateString()),
                $exam->id,
            ])
            ->values();
    }

    /** One exam as a column of the progress table, with the pupil's cell for each subject. */
    private function column(Exam $exam, Collection $results): array
    {
        $grader = $this->grading->forExam($exam);
        $pass = $this->analysis->passMark($exam);

        $cells = $results->mapWithKeys(function (ExamResult $result) use ($exam, $grader, $pass) {
            $marks = $this->results->percent($exam, $result->marks);

            return [$result->subject_id => [
                'marks' => $marks,
                'grade' => $grader->gradeFor($marks)?->grade,
                'absent' => (bool) $result->is_absent && $marks === null,
                'passed' => $marks === null ? null : $marks >= $pass,
            ]];
        });

        $sat = $cells->pluck('marks')->filter(fn ($m) => $m !== null);
        $average = $sat->isNotEmpty() ? round($sat->avg(), 2) : null;

        return [
            'id' => $exam->id,
            'name' => $exam->name,
            'type' => $exam->type,
            'term' => $exam->term?->name,
            'academic_year' => $exam->academicYear?->name ?? $exam->term?->academicYear?->name,
            'average' => $average,
            'grade' => $grader->gradeFor($average)?->grade,
            'cells' => $cells->all(),
        ];
    }

    private function subjectRow(Subject $subject, Collection $columns): array
    {
        $cells = $columns->map(fn (array $c) => $c['cells'][$subject->id] ?? null)->values();
        $sittings = $cells->filter(fn ($cell) => $cell !== null && $cell['marks'] !== null);

        return [
            'subject_id' => $subject->id,
            'name' => $subject->name,
            'code' => $subject->code,
            'cells' => $cells->all(),
            'sat' => $sittings->count(),
            ...(array) $this->movement($sittings->pluck('marks')->values()->all(), $sittings->values()),
        ];
    }

    /**
     * How the latest mark compares with the one before it.
     *
     * @param  array<int, float|null>  $series  marks (or averages), oldest first
     * @param  Collection|null  $cells  the matching cells, to tell a fail turning into a pass
     * @return array{change: float|null, trend: string|null, recovered: bool}|null
     */
    private function movement(array $series, ?Collection $cells): ?array
    {
        $series = array_values(array_filter($series, fn ($m) => $m !== null));
        $count = count($series);

        if ($count < 2) {
            return $cells === null ? null : ['change' => null, 'trend' => null, 'recovered' => false];
        }

        $change = round($series[$count - 1] - $series[$count - 2], 2);

        return [
            'change' => $change,
            'trend' => match (true) {
                $change >= self::STEADY_BAND => 'up',
                $change <= -self::STEADY_BAND => 'down',
                default => 'steady',
            },
            'recovered' => $cells !== null
                && $cells[$count - 2]['passed'] === false
                && $cells[$count - 1]['passed'] === true,
        ];
    }
}
