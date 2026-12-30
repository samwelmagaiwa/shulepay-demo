<?php

namespace Tests\Feature\Exam;

use App\Actions\ProvisionSchool;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Subscription;
use App\Models\Term;
use App\Models\User;
use App\Services\TenancyManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The exam module in a real per-school tenant database — how production runs.
 *
 * Provisions an isolated tenant database (running the tenant migrations, so the
 * exam schema upgrade is exercised for real), drives the whole workflow over
 * HTTP, then drops the database and removes its central rows.
 *
 * Like TenantProvisioningTest it uses no RefreshDatabase: it needs real
 * CREATE DATABASE rights and cleans up after itself.
 */
class TenantExamModuleTest extends TestCase
{
    private ?School $school = null;

    protected function tearDown(): void
    {
        $tenancy = app(TenancyManager::class);
        if ($tenancy->isInitialized()) {
            $tenancy->end();
        }

        if ($this->school) {
            $school = $this->school->fresh();

            if ($school?->database) {
                try {
                    DB::connection('mysql')->statement("DROP DATABASE IF EXISTS `{$school->database}`");
                } catch (\Throwable) {
                    // best-effort
                }
            }

            Subscription::where('school_id', $this->school->id)->delete();
            User::where('school_id', $this->school->id)->forceDelete();
            $school?->forceDelete();
        }

        parent::tearDown();
    }

    public function test_the_exam_workflow_runs_end_to_end_in_a_tenant_database(): void
    {
        foreach (['superadmin', 'admin', 'accountant', 'owner', 'teacher', 'parent'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $slug = 'test-exam-'.substr(md5(uniqid()), 0, 6);
        $this->school = School::create([
            'name' => 'Exam Tenant School', 'code' => 'EXM'.rand(100, 999), 'slug' => $slug,
            'level' => 'primary', 'email' => "admin.{$slug}@test.local",
        ]);

        app(ProvisionSchool::class)->execute($this->school, trialDays: 30, trialPlan: 'pro');
        Subscription::where('school_id', $this->school->id)->update([
            'status' => 'active', 'plan' => 'pro', 'starts_at' => now()->subDays(40), 'expires_at' => now()->addYear(),
        ]);

        $owner = User::create([
            'name' => 'Owner', 'email' => "owner.{$slug}@test.local", 'password' => Hash::make('password'),
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $owner->syncRoles(['admin']);

        $this->assertTenantSchema($this->school->fresh()->database);
        [$class, $math, $english, $ali, $baraka, $term] = $this->seedTenant();

        $call = fn () => $this->actingAs($owner)->withHeaders(['X-School-Slug' => $slug]);

        // The primary scale is seeded on first use.
        $call()->getJson('/api/grading-scale')->assertOk()
            ->assertJsonPath('data.bands.0.min_marks', 81)
            ->assertJsonCount(5, 'data.bands');

        // The class sits both subjects.
        $call()->putJson("/api/class-subjects/{$class}", ['subject_ids' => [$math, $english]])->assertOk();

        // Create, open, enter marks.
        $exam = $call()->postJson('/api/exams', [
            'name' => 'Term 1 Terminal', 'type' => 'terminal', 'term_id' => $term,
            'start_date' => '2026-03-02', 'end_date' => '2026-03-06',
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');

        $call()->postJson("/api/exams/{$exam}/open")->assertOk()->assertJsonPath('data.status', 'open');

        foreach ([$math => [90, 60], $english => [80, 70]] as $subject => [$aliMarks, $barakaMarks]) {
            $call()->putJson("/api/exams/{$exam}/marks", [
                'school_class_id' => $class,
                'subject_id' => $subject,
                'entries' => [
                    ['student_id' => $ali, 'marks' => $aliMarks],
                    ['student_id' => $baraka, 'marks' => $barakaMarks],
                ],
            ])->assertOk()->assertJsonPath('saved', 2);
        }

        // Results, positions and grades.
        $results = $call()->getJson("/api/exams/{$exam}/class-results?school_class_id={$class}")->assertOk();
        $this->assertSame('Ali Juma', $results->json('data.rows.0.full_name'));
        $this->assertSame(1, $results->json('data.rows.0.position'));
        $this->assertSame('A', $results->json('data.rows.0.grade'));
        $this->assertEquals(65, $results->json('data.rows.1.average'));
        $this->assertSame('B', $results->json('data.rows.1.grade'));
        $results->assertJsonPath('data.summary.complete', true);

        // Publish, then a frozen scale and locked marks.
        $call()->postJson("/api/exams/{$exam}/publish")->assertOk()->assertJsonPath('data.status', 'published');
        $call()->putJson("/api/exams/{$exam}/marks", [
            'school_class_id' => $class, 'subject_id' => $math, 'entries' => [['student_id' => $ali, 'marks' => 10]],
        ])->assertStatus(409)->assertJsonPath('code', 'EXAM_PUBLISHED');

        // Report card and PDFs render against the tenant database.
        $card = $call()->getJson("/api/exams/{$exam}/students/{$ali}/report-card")->assertOk();
        $this->assertSame('Darasa la 4', $card->json('data.student.class'));
        $this->assertSame(1, $card->json('data.summary.position'));

        foreach (["/api/exams/{$exam}/students/{$ali}/report-card/pdf", "/api/exams/{$exam}/report-cards/pdf?school_class_id={$class}", "/api/exams/{$exam}/class-results/pdf?school_class_id={$class}"] as $url) {
            $this->assertStringStartsWith('%PDF', $call()->get($url)->assertOk()->getContent(), $url);
        }

        // The staff notification lands in the tenant database.
        $this->assertGreaterThan(0, DB::connection('tenant')->table('school_notifications')->where('type', 'exam_published')->count());
    }

    /** The tenant migration must give the tenant tables the shape the models expect. */
    private function assertTenantSchema(string $database): void
    {
        $columns = fn (string $table) => collect(DB::connection('mysql')->select(
            'SELECT COLUMN_NAME AS name, IS_NULLABLE AS nullable FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [$database, $table],
        ))->mapWithKeys(fn ($c) => [$c->name => $c->nullable === 'YES']);

        $exams = $columns('exams');
        foreach (['academic_year_id', 'type', 'start_date', 'end_date', 'status', 'published_at', 'published_by', 'created_by', 'grading_snapshot'] as $column) {
            $this->assertTrue($exams->has($column), "exams.{$column} is missing");
        }
        $this->assertTrue($exams['school_class_id'], 'exams.school_class_id must be nullable: an exam is no longer tied to one class');
        $this->assertFalse($exams->has('school_id'), 'tenant tables carry no school_id');

        // Guardian accounts need the parent role; the tenant seeder used to omit it.
        // Guard is 'web' — matching the central seeder and Laravel's default auth guard,
        // which is what assignRole()/hasRole()/the `role:` middleware all resolve
        // against. The seeder used to create every tenant role under 'sanctum' instead,
        // so assigning a role to any user created while connected to a tenant database
        // (a new teacher, accountant, or a guardian account created during student
        // registration) failed outright with "There is no role named `x` for guard `web`."
        $roles = DB::connection('mysql')->table("{$database}.roles")->pluck('guard_name', 'name');
        $this->assertSame('web', $roles['parent'] ?? null, 'a provisioned tenant must have the parent role');

        $this->assertTrue($columns('subjects')->has('is_active'));
        foreach (['remarks', 'is_absent', 'entered_by'] as $column) {
            $this->assertTrue($columns('exam_results')->has($column), "exam_results.{$column} is missing");
        }
        $this->assertEqualsCanonicalizing(['id', 'grade', 'min_marks', 'points', 'remark', 'created_at', 'updated_at'], $columns('grading_scales')->keys()->all());
    }

    /** @return array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int} class, math, english, ali, baraka, term */
    private function seedTenant(): array
    {
        $tenancy = app(TenancyManager::class);
        $tenancy->initialize($this->school->fresh());

        $year = AcademicYear::create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_current' => true]);
        $term = Term::create(['academic_year_id' => $year->id, 'name' => 'Muhula 1', 'number' => 1, 'start_date' => '2026-01-15', 'end_date' => '2026-04-30', 'is_current' => true]);
        $class = SchoolClass::create(['name' => 'Darasa la 4', 'sort_order' => 4]);
        $math = Subject::create(['name' => 'Mathematics', 'code' => 'MATH']);
        $english = Subject::create(['name' => 'English', 'code' => 'ENG']);

        $pupils = [];
        foreach ([['Ali', 'Juma', 'ADM1'], ['Baraka', 'Said', 'ADM2']] as [$first, $last, $admission]) {
            $student = Student::create(['first_name' => $first, 'last_name' => $last, 'date_of_birth' => '2015-05-10', 'gender' => 'male', 'status' => 'active']);
            Enrollment::create([
                'student_id' => $student->id, 'school_class_id' => $class->id, 'academic_year_id' => $year->id, 'term_id' => $term->id,
                'admission_number' => $admission, 'status' => 'active', 'admitted_at' => '2026-01-10',
            ]);
            $pupils[] = $student->id;
        }

        $tenancy->end();

        return [$class->id, $math->id, $english->id, $pupils[0], $pupils[1], $term->id];
    }
}
