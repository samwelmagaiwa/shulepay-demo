<?php

namespace Tests\Feature\Exam;

use App\Enums\UserRole;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamResult;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\TeacherAssignment;
use App\Models\Term;
use App\Models\User;
use App\Services\Exam\TeacherAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Shared world for the exam-module tests: one primary school with a class of
 * three pupils (Ali, Baraka, Chausiku) sitting Mathematics and English, plus a
 * second school whose data must never leak into the first.
 */
abstract class ExamTestCase extends TestCase
{
    use RefreshDatabase;

    protected School $school;

    protected School $otherSchool;

    protected AcademicYear $year;

    protected Term $term;

    protected SchoolClass $class;

    protected SchoolClass $otherClass;

    protected Subject $math;

    protected Subject $english;

    /** @var array<string, Student> keyed ali / baraka / chausiku */
    protected array $students = [];

    protected Student $otherStudent;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (UserRole::all() as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->school = School::create(['name' => 'Msingi', 'code' => 'MSG', 'slug' => 'msingi', 'level' => 'primary']);
        $this->otherSchool = School::create(['name' => 'Sekondari', 'code' => 'SEK', 'slug' => 'sekondari', 'level' => 'secondary']);

        $this->year = AcademicYear::create(['school_id' => $this->school->id, 'name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_current' => true]);
        $this->term = Term::create(['academic_year_id' => $this->year->id, 'name' => 'Muhula 1', 'number' => 1, 'start_date' => '2026-01-01', 'end_date' => '2026-04-30', 'is_current' => true]);

        $this->class = SchoolClass::create(['school_id' => $this->school->id, 'name' => 'Darasa la 5', 'sort_order' => 5]);
        $this->math = Subject::create(['school_id' => $this->school->id, 'name' => 'Mathematics', 'code' => 'MATH']);
        $this->english = Subject::create(['school_id' => $this->school->id, 'name' => 'English', 'code' => 'ENG']);

        foreach (['ali' => ['Ali', 'Juma'], 'baraka' => ['Baraka', 'Said'], 'chausiku' => ['Chausiku', 'Omari']] as $key => [$first, $last]) {
            $this->students[$key] = $this->enrol($first, $last, $this->class, $this->year, $this->school, 'MSG-'.strtoupper(substr($key, 0, 3)));
        }

        // A second school, with its own class and pupil.
        $otherYear = AcademicYear::create(['school_id' => $this->otherSchool->id, 'name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_current' => true]);
        $this->otherClass = SchoolClass::create(['school_id' => $this->otherSchool->id, 'name' => 'Kidato cha 1', 'sort_order' => 1]);
        $this->otherStudent = $this->enrol('Zawadi', 'Other', $this->otherClass, $otherYear, $this->otherSchool, 'SEK-1');
    }

    protected function enrol(string $first, string $last, SchoolClass $class, AcademicYear $year, School $school, string $admission): Student
    {
        $student = Student::create(['first_name' => $first, 'last_name' => $last, 'status' => 'active']);

        Enrollment::create([
            'student_id' => $student->id,
            'school_id' => $school->id,
            'school_class_id' => $class->id,
            'academic_year_id' => $year->id,
            'admission_number' => $admission,
            'status' => 'active',
            'admitted_at' => '2026-01-10',
        ]);

        return $student;
    }

    /** Act as a new user with the given role, in the given school (default: the main one). */
    protected function actingAsRole(string $role, ?School $school = null): static
    {
        $user = User::factory()->create(['school_id' => ($school ?? $this->school)->id]);
        $user->assignRole($role);

        // Classroom teachers may only enter marks for their own assignments; the
        // default test teacher teaches every subject of the main class.
        if (in_array($role, TeacherAssignmentService::restrictedRoles(), true) && ($school ?? $this->school)->is($this->school)) {
            foreach ([$this->math, $this->english] as $subject) {
                TeacherAssignment::create(['user_id' => $user->id, 'school_class_id' => $this->class->id, 'subject_id' => $subject->id]);
            }
        }

        return $this->actingAsUser($user);
    }

    protected function actingAsUser(User $user): static
    {
        // The auth guard and the bound active school are cached for the life of
        // the test's application, so switching user mid-test needs both cleared.
        Auth::forgetGuards();
        app()->forgetInstance('active_school');

        return $this->withToken($user->createToken('t')->plainTextToken);
    }

    protected function assignSubjects(?SchoolClass $class = null, ?array $subjects = null): void
    {
        ($class ?? $this->class)->subjects()->sync(collect($subjects ?? [$this->math, $this->english])->pluck('id')->all());
    }

    protected function makeExam(string $status = Exam::STATUS_OPEN, array $overrides = []): Exam
    {
        return Exam::create($overrides + [
            'school_id' => $this->school->id,
            'academic_year_id' => $this->year->id,
            'term_id' => $this->term->id,
            'name' => 'Term 1 Mid-term',
            'type' => 'midterm',
            'status' => $status,
        ]);
    }

    /**
     * Write results straight to the database.
     *
     * @param  array<string, array<string, float|string|null>>  $matrix  student key => [subject key => marks | 'absent']
     */
    protected function seedMarks(Exam $exam, array $matrix): void
    {
        $subjects = ['math' => $this->math, 'english' => $this->english];

        foreach ($matrix as $studentKey => $marks) {
            foreach ($marks as $subjectKey => $value) {
                ExamResult::create([
                    'exam_id' => $exam->id,
                    'student_id' => $this->students[$studentKey]->id,
                    'subject_id' => $subjects[$subjectKey]->id,
                    'marks' => $value === 'absent' ? null : $value,
                    'is_absent' => $value === 'absent',
                ]);
            }
        }
    }

    /** A guardian account linked to the given pupils. */
    protected function makeParent(Student ...$children): User
    {
        $user = User::factory()->create(['school_id' => $this->school->id]);
        $user->assignRole(UserRole::Parent->value);

        $guardian = Guardian::create(['first_name' => 'Mzazi', 'last_name' => 'Wa Watoto', 'phone' => '07'.str_pad((string) $user->id, 8, '0', STR_PAD_LEFT), 'user_id' => $user->id]);
        $guardian->students()->attach(collect($children)->pluck('id')->all());

        return $user;
    }
}
