<?php

namespace App\Services\Exam;

use App\Enums\SchoolLevel;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\TeacherAssignment;
use App\Models\Term;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Presentation data for the exam module: a school year with two terms, classes with pupils and guardians,
 * subjects, teachers with their assignments, attendance, and four exams in every state, with marks that
 * look like a real school's (abilities, hard and easy subjects, a few absentees, steady progress).
 *
 * Run with:  php artisan exams:seed-demo <school-slug>
 *
 * Safe to run twice: whatever already exists (year, terms, classes, subjects, exams by name) is reused, and
 * pupils are only added to classes that have fewer than the demo roster. Guardians are created without SMS
 * switched on, so publishing demo results can never text a real phone.
 */
final class ExamDemoSeeder
{
    private School $school;

    private bool $secondary;

    /** @var array<string, int> */
    private array $made = ['students' => 0, 'teachers' => 0, 'exams' => 0, 'marks' => 0, 'attendance' => 0];

    private const FEMALE = ['Neema', 'Amina', 'Zawadi', 'Rehema', 'Fatuma', 'Upendo', 'Grace', 'Happiness', 'Mariam', 'Joyce', 'Esther', 'Asha', 'Latifa', 'Zuhura', 'Imani', 'Subira', 'Naomi', 'Salma', 'Rose', 'Agnes'];

    private const MALE = ['Juma', 'Hamisi', 'Baraka', 'Emmanuel', 'Salum', 'Daudi', 'Elias', 'Rajabu', 'Kelvin', 'Ibrahim', 'Frank', 'Said', 'Peter', 'Joseph', 'Omari', 'Godfrey', 'Mussa', 'Denis', 'Abdallah', 'Samson'];

    private const LAST = ['Mwakilema', 'Mushi', 'Kimaro', 'Massawe', 'Mrema', 'Mwanga', 'Sanga', 'Mwaipopo', 'Msuya', 'Mbwambo', 'Chacha', 'Magesa', 'Ngowi', 'Swai', 'Komba', 'Lyimo', 'Shayo', 'Temba', 'Nnko', 'Mkude', 'Kisanga', 'Mollel', 'Mwinyi', 'Bakari'];

    public function __construct(
        private readonly MarksService $marks,
        private readonly ExamWorkflowService $workflow,
        private readonly ExamResultsService $results,
        private readonly ExamCommentService $comments,
    ) {}

    /** @return array<string, int> what was created */
    public function run(School $school): array
    {
        $this->school = $school;
        $this->secondary = in_array($school->level, [SchoolLevel::Secondary, SchoolLevel::Sekondari], true);

        $year = $this->year();
        [$term1, $term2] = $this->terms($year);
        $classes = $this->classes();
        $subjects = $this->subjects();
        foreach ($classes as $class) {
            $class->subjects()->syncWithoutDetaching($subjects->pluck('id')->all());
            $this->roster($class, $year);
        }
        $staff = $this->staff();
        $this->assignTeachers($classes, $subjects, $staff['teachers']);
        $actor = $staff['coordinator'];

        $this->attendance($classes, $term1);
        $this->attendance($classes, $term2);

        $y = (int) $year->start_date->year;
        $terminal1 = $this->exam($actor, $term1, 'Term 1 Terminal Exam', 'terminal', "{$y}-06-08", "{$y}-06-19", 'published', 0, ['next_term_opens' => "{$y}-07-13"]);
        $midterm = $this->exam($actor, $term2, 'Term 2 Mid-term Test', 'midterm', "{$y}-09-14", "{$y}-09-18", 'published', 1, ['next_term_opens' => ($y + 1).'-01-11']);
        $terminal2 = $this->exam($actor, $term2, 'Term 2 Terminal Exam', 'terminal', "{$y}-11-23", "{$y}-12-04", 'open', 2, [
            'marks_deadline' => now()->addDays(7)->toDateString(),
            'next_term_opens' => ($y + 1).'-01-11',
        ]);
        $this->exam($actor, $term2, 'Weekly Test — '.($this->secondary ? 'Mathematics' : 'Hisabati'), 'test', null, null, 'draft', 3, ['out_of' => 50]);

        if ($terminal2) {
            $this->submitSome($terminal2, $classes, $subjects, $actor);
        }

        return $this->made;
    }

    // ── calendar, classes, subjects ──────────────────────────────────────────

    private function year(): AcademicYear
    {
        $existing = ExamScope::whereSchool(AcademicYear::query())->where('is_current', true)->first()
            ?? ExamScope::whereSchool(AcademicYear::query())->latest('id')->first();
        if ($existing) {
            return $existing;
        }
        $y = (int) now()->year;

        return AcademicYear::create($this->scoped(['name' => (string) $y, 'start_date' => "{$y}-01-12", 'end_date' => "{$y}-12-04", 'is_current' => true]));
    }

    /** @return array{0: Term, 1: Term} */
    private function terms(AcademicYear $year): array
    {
        $y = (int) $year->start_date->year;
        $make = fn (int $n, string $name, string $from, string $to) => Term::query()->where('academic_year_id', $year->id)->where('number', $n)->first()
            ?? Term::create(['academic_year_id' => $year->id, 'name' => $name, 'number' => $n, 'start_date' => $from, 'end_date' => $to, 'is_current' => $n === 2]);

        return [
            $make(1, 'Term 1', "{$y}-01-12", "{$y}-06-26"),
            $make(2, 'Term 2', "{$y}-07-13", "{$y}-12-04"),
        ];
    }

    /** @return Collection<int, SchoolClass> */
    private function classes()
    {
        $wanted = $this->secondary
            ? [['Form 2', 'A', 2], ['Form 2', 'B', 2], ['Form 3', 'A', 3], ['Form 4', 'A', 4]]
            : [['Darasa la 4', null, 4], ['Darasa la 5', null, 5], ['Darasa la 6', null, 6]];

        return collect($wanted)->map(function ($row) {
            [$name, $stream, $order] = $row;
            $query = ExamScope::classes()->where('name', $name);
            $stream === null ? $query->whereNull('stream') : $query->where('stream', $stream);

            return $query->first() ?? SchoolClass::create($this->scoped(['name' => $name, 'stream' => $stream, 'sort_order' => $order, 'capacity' => 45]));
        });
    }

    /** @return Collection<int, Subject> */
    private function subjects()
    {
        $wanted = $this->secondary
            ? ['Kiswahili' => 'KIS', 'English' => 'ENG', 'Mathematics' => 'MATH', 'Physics' => 'PHY', 'Chemistry' => 'CHEM', 'Biology' => 'BIO', 'Geography' => 'GEO', 'History' => 'HIST', 'Civics' => 'CIV', 'Commerce' => 'COM']
            : ['Kiswahili' => 'KIS', 'English' => 'ENG', 'Hisabati' => 'HES', 'Sayansi na Teknolojia' => 'SAY', 'Maarifa ya Jamii' => 'MJI', 'Uraia na Maadili' => 'URA'];

        return collect($wanted)->map(fn ($code, $name) => ExamScope::whereSchool(Subject::query())->where('name', $name)->first()
            ?? Subject::create($this->scoped(['name' => $name, 'code' => $code, 'is_active' => true])))->values();
    }

    // ── pupils, guardians ────────────────────────────────────────────────────

    private function roster(SchoolClass $class, AcademicYear $year): void
    {
        $have = ExamScope::activeEnrollments()->where('enrollments.school_class_id', $class->id)->count();
        $target = 12;
        $age = 6 + (int) preg_replace('/\D/', '', $class->name) + ($this->secondary ? 6 : 0);

        for ($i = $have; $i < $target; $i++) {
            $female = $i % 2 === 1;
            $pool = $female ? self::FEMALE : self::MALE;
            $seed = crc32($class->id.'|'.$i);
            $first = $pool[$seed % count($pool)];
            $last = self::LAST[($seed >> 3) % count(self::LAST)];
            $middle = ($female ? self::FEMALE : self::MALE)[($seed >> 6) % count($pool)];

            $student = Student::create([
                'first_name' => $first,
                'middle_name' => $middle === $first ? null : $middle,
                'last_name' => $last,
                'gender' => $female ? 'female' : 'male',
                'date_of_birth' => now()->subYears($age)->subDays($seed % 300)->toDateString(),
                'status' => 'active',
            ]);

            Enrollment::create(Tenant::stripSchoolId([
                'student_id' => $student->id,
                'school_id' => $this->school->id,
                'school_class_id' => $class->id,
                'academic_year_id' => $year->id,
                'admission_number' => $this->admissionNumber($year),
                'status' => 'active',
                'admitted_at' => $year->start_date->toDateString(),
            ]));

            $guardian = Guardian::create([
                'first_name' => ($female ? self::MALE : self::FEMALE)[($seed >> 9) % 20],
                'last_name' => $last,
                'phone' => '+255700'.str_pad((string) ($seed % 1000000), 6, '0', STR_PAD_LEFT),
            ]);
            // Not primary and no SMS: demo guardians must never be texted.
            $student->guardians()->attach($guardian->id, ['relation' => $female ? 'mzazi' : 'mlezi', 'is_primary' => false, 'receives_sms' => false]);

            $this->made['students']++;
        }
    }

    private function admissionNumber(AcademicYear $year): string
    {
        $prefix = strtoupper(Str::limit(preg_replace('/[^A-Za-z]/', '', (string) $this->school->code) ?: 'DM', 3, ''));
        $n = Enrollment::query()->count() + 1;
        do {
            $number = sprintf('%s-%d-%03d', $prefix, $year->start_date->year, $n++);
        } while (Enrollment::query()->where('admission_number', $number)->exists());

        return $number;
    }

    // ── staff ────────────────────────────────────────────────────────────────

    /** @return array{coordinator: User, teachers: list<User>} */
    private function staff(): array
    {
        $slug = $this->school->slug;
        $make = function (string $role, string $name, string $key) use ($slug) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
            $email = "{$key}.{$slug}@demo.shulepay.test";
            $user = User::query()->where('email', $email)->first();
            if (! $user) {
                $user = User::create(Tenant::stripSchoolId([
                    'name' => $name, 'email' => $email, 'password' => Hash::make(Str::random(24)),
                    'school_id' => $this->school->id, 'is_active' => true,
                ]));
                $user->syncRoles([$role]);
                $this->made['teachers']++;
            }

            return $user;
        };

        if ($this->secondary) {
            $make('headmaster', 'Mwl. Peter Mwakilema', 'headmaster');
            $coordinator = $make('academic_sec', 'Mwl. Rehema Mushi', 'academic');
            $teachers = [
                $make('teacher_sec', 'Mwl. Hamisi Kimaro', 'teacher1'),
                $make('teacher_sec', 'Mwl. Zawadi Massawe', 'teacher2'),
                $make('teacher_sec', 'Mwl. Daudi Mrema', 'teacher3'),
                $make('teacher_sec', 'Mwl. Fatuma Sanga', 'teacher4'),
            ];
        } else {
            $make('head_teacher', 'Mwl. Mkuu Joseph Mwakilema', 'head');
            $coordinator = $make('academic_pri', 'Mwl. Neema Mushi', 'academic');
            $teachers = [
                $make('teacher_pri', 'Mwl. Baraka Kimaro', 'teacher1'),
                $make('teacher_pri', 'Mwl. Upendo Massawe', 'teacher2'),
                $make('teacher_pri', 'Mwl. Salum Mrema', 'teacher3'),
            ];
        }

        return ['coordinator' => $coordinator, 'teachers' => $teachers];
    }

    private function assignTeachers($classes, $subjects, array $teachers): void
    {
        $i = 0;
        foreach ($subjects as $subject) {
            $teacher = $teachers[$i++ % count($teachers)];
            foreach ($classes as $class) {
                TeacherAssignment::firstOrCreate(['user_id' => $teacher->id, 'school_class_id' => $class->id, 'subject_id' => $subject->id]);
            }
        }
    }

    // ── attendance ───────────────────────────────────────────────────────────

    private function attendance($classes, Term $term): void
    {
        $from = $term->start_date->copy();
        $to = $term->end_date->copy()->min(now()->startOfDay());
        if ($to->lt($from)) {
            return;
        }

        $rows = [];
        $stamp = now()->toDateTimeString();
        foreach ($classes as $class) {
            $studentIds = $this->results->enrolled($class)->pluck('student_id');
            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                if ($day->isWeekend()) {
                    continue;
                }
                foreach ($studentIds as $studentId) {
                    $roll = crc32($studentId.'|'.$day->toDateString()) % 100;
                    $rows[] = ([
                        'date' => $day->toDateString(),
                        'school_class_id' => $class->id,
                        'student_id' => $studentId,
                        'status' => $roll < 5 ? 'absent' : ($roll < 8 ? 'late' : 'present'),
                        'created_at' => $stamp,
                        'updated_at' => $stamp,
                    ]);
                }
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            $this->made['attendance'] += Attendance::query()->insertOrIgnore($chunk);
        }
    }

    // ── exams and marks ──────────────────────────────────────────────────────

    /**
     * Create an exam in the requested state, with believable marks for it.
     *
     * @param  int  $round  0 = oldest exam; later rounds score a little higher, as pupils progress
     */
    private function exam(User $actor, Term $term, string $name, string $type, ?string $start, ?string $end, string $state, int $round, array $extra = []): ?Exam
    {
        $exists = Exam::query()->where('term_id', $term->id)->where('name', $name)->first();
        if ($exists) {
            return null;
        }

        $exam = Exam::create(array_filter([
            'school_id' => Tenant::active() ? null : $this->school->id,
            'academic_year_id' => $term->academic_year_id,
            'term_id' => $term->id,
            'name' => $name,
            'type' => $type,
            'start_date' => $start,
            'end_date' => $end,
            'status' => Exam::STATUS_DRAFT,
            'all_classes' => true,
            'created_by' => $actor->id,
            'out_of' => $extra['out_of'] ?? 100,
            'marks_deadline' => $extra['marks_deadline'] ?? null,
            'next_term_opens' => $extra['next_term_opens'] ?? null,
            'require_comments' => true,
        ], fn ($v) => $v !== null));
        $this->made['exams']++;

        if ($state === 'draft') {
            return $exam;
        }

        $this->workflow->open($exam);
        $classes = ExamScope::classesFor($exam)->get();
        // The open exam is only partly marked: some subjects complete, one half done, the rest still empty.
        $skip = $state === 'open' ? $this->unfinished($classes) : [];

        foreach ($classes as $class) {
            $students = $this->results->enrolled($class);
            foreach ($this->results->subjectsFor($class) as $subject) {
                $mode = $skip[$class->id.'-'.$subject->id] ?? 'all';
                if ($mode === 'none') {
                    continue;
                }
                $entries = [];
                foreach ($students->values() as $position => $enrollment) {
                    if ($mode === 'half' && $position >= (int) ceil($students->count() / 2)) {
                        break;
                    }
                    $entries[] = $this->entry($enrollment->student_id, $subject->name, $round, (int) $exam->out_of);
                }
                $this->marks->save($exam, $class, $subject, $entries, $actor);
                $this->made['marks'] += count($entries);
            }
        }

        if ($state === 'published') {
            // The way a school does it: group comments from the score bands, the class teacher submits, the head approves.
            $this->comments->apply($exam, null, 'teacher', true, $actor);
            $this->comments->apply($exam, null, 'head', true, $actor);
            // only classes with marked pupils take part (a class without subjects has nothing to comment on)
            $marked = collect($this->comments->status($exam)['classes'])->pluck('id');
            foreach ($classes->whereIn('id', $marked) as $class) {
                $this->comments->submit($exam, $class, 'teacher', $actor);
                $this->comments->submit($exam, $class, 'head', $actor);
            }
            $this->workflow->publish($exam, $actor->id);
        } elseif ($state === 'open' && $classes->isNotEmpty()) {
            // The class teacher of the first class has finished; the head has not, so the exam waits for approval.
            $first = $classes->first();
            $this->comments->apply($exam, $first, 'teacher', true, $actor);
            try {
                $this->comments->submit($exam, $first, 'teacher', $actor);
            } catch (ExamException) {
                // marks still arriving for that class: nothing to sign yet
            }
        }

        return $exam->refresh();
    }

    /** @return array<string, string> "classId-subjectId" => none|half, for the exam that is still being marked */
    private function unfinished($classes): array
    {
        $plan = [];
        $n = 0;
        foreach ($classes as $class) {
            foreach ($this->results->subjectsFor($class) as $subject) {
                $n++;
                if ($n % 5 === 0) {
                    $plan[$class->id.'-'.$subject->id] = 'none';
                } elseif ($n % 7 === 0) {
                    $plan[$class->id.'-'.$subject->id] = 'half';
                }
            }
        }

        return $plan;
    }

    /** One pupil's mark: their ability, how hard the subject is, how the term is going, and a little luck. */
    private function entry(int $studentId, string $subject, int $round, int $outOf): array
    {
        $ability = 26 + (crc32('ability|'.$studentId) % 6600) / 100;           // 26 – 92, so a few pupils really struggle
        $hard = ((crc32('subject|'.$subject) % 15) - 8);                          // −8 … +6
        $luck = ((crc32($studentId.'|'.$subject.'|'.$round) % 17) - 8);           // −8 … +8
        $percent = max(4, min(98, round($ability + $hard + $luck + $round * 2.5)));

        if (crc32('absent|'.$studentId.'|'.$subject.'|'.$round) % 100 < 3) {
            return ['student_id' => $studentId, 'marks' => null, 'absent' => true];
        }

        return ['student_id' => $studentId, 'marks' => round($percent / 100 * $outOf, 1), 'absent' => false];
    }

    private function submitSome(Exam $exam, $classes, $subjects, User $actor): void
    {
        foreach ($classes as $class) {
            foreach ($this->results->subjectsFor($class) as $subject) {
                try {
                    $this->marks->submit($exam, $class, $subject, $actor);
                } catch (ExamException) {
                    // incomplete subjects stay open, which is the point of the demo
                }
            }
        }
    }

    /** Attributes for a school-owned row: the school id only exists in the shared database. */
    private function scoped(array $attributes): array
    {
        return Tenant::stripSchoolId($attributes + ['school_id' => $this->school->id]);
    }
}
