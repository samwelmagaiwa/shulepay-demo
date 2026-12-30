<?php

namespace Tests\Feature;

use App\Actions\ProvisionSchool;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Subscription;
use App\Models\TeacherAssignment;
use App\Models\User;
use App\Services\TenancyManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Registering teachers from the staff page of a school with its own database: a teacher is
 * given classes and subjects with the account, and signs in to exactly those.
 *
 * Like the other tenant tests it uses no RefreshDatabase and cleans up after itself.
 */
class TeacherStaffTest extends TestCase
{
    private ?School $school = null;

    private ?User $owner = null;

    private int $classId;

    private int $mathId;

    private int $unrelatedId;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['superadmin', 'admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $slug = 'test-tch-'.substr(md5(uniqid()), 0, 6);
        $this->school = School::create([
            'name' => 'Teacher School', 'code' => 'TCH'.random_int(100, 999), 'slug' => $slug,
            'level' => 'primary', 'email' => "admin.{$slug}@test.local",
        ]);
        app(ProvisionSchool::class)->execute($this->school, trialDays: 30, trialPlan: 'enterprise');

        $this->owner = User::where('email', "owner.{$slug}@test.local")->first() ?? User::create([
            'name' => 'Owner', 'email' => "owner.{$slug}@test.local", 'password' => Hash::make('password'),
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $this->owner->syncRoles(['admin']);
    }

    protected function tearDown(): void
    {
        $tenancy = app(TenancyManager::class);
        if ($tenancy->isInitialized()) {
            $tenancy->end();
        }

        if ($database = $this->school?->fresh()?->database) {
            DB::connection('mysql')->statement("DROP DATABASE IF EXISTS `{$database}`");
        }
        if ($this->school) {
            Subscription::where('school_id', $this->school->id)->delete();
            foreach (User::where('school_id', $this->school->id)->get() as $user) {
                $user->syncRoles([]);
                $user->tokens()->delete();
                $user->delete();
            }
            $this->school->fresh()?->forceDelete();
        }

        parent::tearDown();
    }

    private function inSchool(callable $work): mixed
    {
        $tenancy = app(TenancyManager::class);
        $tenancy->initialize($this->school->fresh());
        try {
            return $work();
        } finally {
            $tenancy->end();
        }
    }

    private function seedAcademics(): void
    {
        $this->inSchool(function () {
            $year = AcademicYear::create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_current' => true]);
            $class = SchoolClass::create(['name' => 'Darasa la 4', 'sort_order' => 4]);
            $math = Subject::create(['name' => 'Mathematics', 'code' => 'MATH']);
            $unrelated = Subject::create(['name' => 'French', 'code' => 'FRE']);
            $class->subjects()->sync([$math->id]);
            $student = Student::create(['first_name' => 'Ali', 'last_name' => 'Juma', 'date_of_birth' => '2015-05-10', 'gender' => 'male', 'status' => 'active']);
            Enrollment::create([
                'student_id' => $student->id, 'school_class_id' => $class->id, 'academic_year_id' => $year->id,
                'admission_number' => 'ADM1', 'status' => 'active', 'admitted_at' => '2026-01-10',
            ]);
            [$this->classId, $this->mathId, $this->unrelatedId] = [$class->id, $math->id, $unrelated->id];
        });
    }

    private function asOwner(string $method, string $url, array $data = [])
    {
        app(TenancyManager::class)->end();
        $this->app['auth']->forgetGuards();
        app()->forgetInstance('active_school');

        return $this->actingAs($this->owner)->withHeaders(['X-School-Slug' => $this->school->slug])->json($method, $url, $data);
    }

    private function newTeacher(array $overrides = []): array
    {
        return $overrides + ['name' => 'Mwalimu Neema', 'email' => uniqid('neema').'@test.local', 'role' => 'teacher'];
    }

    private function accounts(): int
    {
        return $this->inSchool(fn () => User::count());
    }

    public function test_a_teacher_is_registered_with_classes_and_signs_in_to_those(): void
    {
        $this->seedAcademics();
        $this->asOwner('GET', '/api/users/roles')->assertOk()->assertJsonFragment(['value' => 'teacher', 'label' => 'Teacher']);

        $data = $this->newTeacher(['assignments' => [['school_class_id' => $this->classId, 'subject_id' => $this->mathId]]]);
        $created = $this->asOwner('POST', '/api/users', $data)->assertCreated()
            ->assertJsonPath('teaching.0.class', 'Darasa la 4')
            ->assertJsonPath('teaching.0.subject', 'Mathematics')
            ->assertJsonMissingPath('password')
            ->json('id');

        $listed = collect($this->asOwner('GET', '/api/users')->assertOk()->json('data'))->firstWhere('id', $created);
        $this->assertSame([['school_class_id' => $this->classId, 'subject_id' => $this->mathId, 'class' => 'Darasa la 4', 'subject' => 'Mathematics']], $listed['teaching']);

        $token = $this->inSchool(fn () => User::findOrFail($created)->createToken('t')->plainTextToken);

        $this->asToken($token, '/api/my-teaching')->assertOk()->assertJsonPath('data.totals.students', 1);
        $this->asToken($token, "/api/my-teaching/students?school_class_id={$this->classId}&subject_id={$this->mathId}")
            ->assertOk()->assertJsonPath('data.students.0.full_name', 'Ali Juma');
        $this->asToken($token, '/api/students')->assertForbidden();
    }

    /** One signed-in request, resolved from the token as a fresh server process would. */
    private function asToken(string $token, string $url)
    {
        app(TenancyManager::class)->end();
        $this->app['auth']->forgetGuards();
        app()->forgetInstance('active_school');

        return $this->flushHeaders()
            ->withHeaders(['Authorization' => "Bearer {$token}", 'X-School-Id' => (string) $this->school->id])
            ->getJson($url);
    }

    public function test_classes_are_required_and_must_be_real(): void
    {
        $this->seedAcademics();
        $before = $this->accounts();

        $this->asOwner('POST', '/api/users', $this->newTeacher())->assertStatus(422)->assertJsonValidationErrors('assignments');
        $this->asOwner('POST', '/api/users', $this->newTeacher(['role' => 'teacher_pri', 'assignments' => []]))
            ->assertStatus(422)->assertJsonValidationErrors('assignments');
        // A subject the class does not take, and a class that does not exist.
        foreach ([[$this->classId, $this->unrelatedId], [999999, $this->mathId]] as [$class, $subject]) {
            $this->asOwner('POST', '/api/users', $this->newTeacher(['assignments' => [['school_class_id' => $class, 'subject_id' => $subject]]]))
                ->assertStatus(422)->assertJsonPath('code', 'SUBJECT_NOT_IN_CLASS');
        }
        $this->asOwner('POST', '/api/users', $this->newTeacher(['assignments' => [['school_class_id' => 'x']]]))->assertStatus(422);

        $this->assertSame($before, $this->accounts(), 'a refused teacher leaves no account behind');
    }

    public function test_a_school_without_subjects_yet_can_still_register_teachers(): void
    {
        $this->asOwner('POST', '/api/users', $this->newTeacher())->assertCreated()->assertJsonPath('teaching', []);
    }

    public function test_a_plan_without_the_academic_module_does_not_ask_for_classes(): void
    {
        $this->seedAcademics();
        Subscription::where('school_id', $this->school->id)->update(['status' => 'active', 'plan' => 'basic', 'starts_at' => now()->subDays(40), 'expires_at' => now()->addYear()]);

        $this->asOwner('POST', '/api/users', $this->newTeacher())->assertCreated();
        $this->asOwner('POST', '/api/users', $this->newTeacher(['assignments' => [['school_class_id' => $this->classId, 'subject_id' => $this->mathId]]]))
            ->assertStatus(422)->assertJsonValidationErrors('assignments');
    }

    public function test_editing_keeps_or_replaces_classes_and_leaving_teaching_removes_them(): void
    {
        $this->seedAcademics();
        $id = $this->asOwner('POST', '/api/users', $this->newTeacher(['assignments' => [['school_class_id' => $this->classId, 'subject_id' => $this->mathId]]]))
            ->assertCreated()->json('id');
        $count = fn () => $this->inSchool(fn () => TeacherAssignment::where('user_id', $id)->count());

        // A name change leaves the classes alone.
        $this->asOwner('PUT', "/api/users/{$id}", ['name' => 'Neema J'])->assertOk()->assertJsonCount(1, 'teaching');
        // Clearing them is refused while the person still teaches.
        $this->asOwner('PUT', "/api/users/{$id}", ['assignments' => []])->assertStatus(422);
        $this->assertSame(1, $count());
        // Teacher to class teacher keeps them.
        $this->asOwner('PUT', "/api/users/{$id}", ['role' => 'teacher_pri'])->assertOk()->assertJsonCount(1, 'teaching');
        // Moving to the office removes them.
        $this->asOwner('PUT', "/api/users/{$id}", ['role' => 'accountant'])->assertOk()->assertJsonCount(0, 'teaching');
        $this->assertSame(0, $count());
        // And coming back asks for classes again.
        $this->asOwner('PUT', "/api/users/{$id}", ['role' => 'teacher', 'name' => 'Changed'])->assertStatus(422);
        $this->assertSame('Neema J', $this->inSchool(fn () => User::findOrFail($id)->name), 'nothing is saved when refused');
    }
}
