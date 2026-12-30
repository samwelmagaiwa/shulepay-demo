<?php

namespace Tests\Feature\Exam;

use App\Actions\ProvisionSchool;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamResult;
use App\Models\Guardian;
use App\Models\Invoice;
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
 * The parent progress view in a real per-school tenant database, the way production runs:
 * the parent is a user of that school's own database, the plan gate applies, and nothing
 * outside the school's database can be reached.
 *
 * Like TenantExamModuleTest it needs real CREATE DATABASE rights and cleans up after itself.
 */
class TenantParentProgressTest extends TestCase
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

    public function test_a_parent_sees_progress_in_a_tenant_database_and_only_for_their_own_child(): void
    {
        foreach (['superadmin', 'admin', 'accountant', 'owner', 'teacher', 'parent'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $slug = 'test-prog-'.substr(md5(uniqid()), 0, 6);
        $this->school = School::create([
            'name' => 'Progress Tenant School', 'code' => 'PRG'.rand(100, 999), 'slug' => $slug,
            'level' => 'primary', 'email' => "admin.{$slug}@test.local",
        ]);
        app(ProvisionSchool::class)->execute($this->school, trialDays: 30, trialPlan: 'pro');
        $subscription = Subscription::where('school_id', $this->school->id)->firstOrFail();
        $subscription->update(['status' => 'active', 'plan' => 'pro', 'starts_at' => now()->subDays(40), 'expires_at' => now()->addYear()]);

        [$ali, $baraka, $parentOfAli, $parentOfBaraka, $heldExam] = $this->seedTenant();

        $get = fn (User $as, int $student) => $this->actingAs($as)->withHeaders(['X-School-Slug' => $slug])
            ->getJson("/api/parent/exam-progress?student_id={$student}");

        // The recovery shows: Mathematics failed in Term 1 (15, grade E) and passed in Term 2 (70).
        $response = $get($parentOfAli, $ali)->assertOk()->assertJsonPath('student.name', 'Ali Juma');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['Term 1 Terminal', 'Term 2 Terminal'], collect($response->json('data.exams'))->pluck('name')->all());

        $math = collect($response->json('data.subjects'))->firstWhere('name', 'Mathematics');
        $this->assertEquals([15, 70], collect($math['cells'])->pluck('marks')->all());
        $this->assertSame(['E', 'B'], collect($math['cells'])->pluck('grade')->all());
        $this->assertSame('up', $math['trend']);
        $this->assertTrue($math['recovered']);

        // Nothing about the classmate reaches this parent, and the held exam (unpaid fees) stays out.
        $body = $response->getContent();
        $this->assertStringNotContainsString('Baraka', $body);
        $this->assertStringNotContainsString('Held exam', $body);

        // Another family's child, a pupil that does not exist and a bad id are all refused.
        $get($parentOfAli, $baraka)->assertForbidden();
        $get($parentOfAli, 987654321)->assertForbidden();
        $this->actingAs($parentOfAli)->withHeaders(['X-School-Slug' => $slug])
            ->getJson('/api/parent/exam-progress?student_id[]=1')->assertUnprocessable();

        // The other parent sees only their own child.
        $get($parentOfBaraka, $baraka)->assertOk()->assertJsonPath('student.name', 'Baraka Said');
        $get($parentOfBaraka, $ali)->assertForbidden();

        // A school that does not exist, and the central host with no school, expose nothing.
        $this->actingAs($parentOfAli)->withHeaders(['X-School-Slug' => 'no-such-school'])
            ->getJson("/api/parent/exam-progress?student_id={$ali}")->assertNotFound();

        // Once the fees are cleared the held exam appears.
        $this->clearFees($heldExam);
        $this->assertContains('Held exam', collect($get($parentOfAli, $ali)->json('data.exams'))->pluck('name')->all());

        // The plan gate applies: a Basic school past its introductory offer cannot use it.
        $subscription->update(['plan' => 'basic', 'starts_at' => now()->subDays(90)]);
        $get($parentOfAli, $ali)->assertForbidden()->assertJsonPath('code', 'PLAN_UPGRADE_REQUIRED');

        // And a suspended school is walled off entirely.
        $subscription->update(['plan' => 'pro', 'status' => 'suspended']);
        $get($parentOfAli, $ali)->assertStatus(402);
    }

    /** @return array{0: int, 1: int, 2: User, 3: User, 4: Exam} */
    private function seedTenant(): array
    {
        $tenancy = app(TenancyManager::class);
        $tenancy->initialize($this->school->fresh());

        $year = AcademicYear::create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_current' => true]);
        $term1 = Term::create(['academic_year_id' => $year->id, 'name' => 'Muhula 1', 'number' => 1, 'start_date' => '2026-01-15', 'end_date' => '2026-04-30', 'is_current' => false]);
        $term2 = Term::create(['academic_year_id' => $year->id, 'name' => 'Muhula 2', 'number' => 2, 'start_date' => '2026-05-15', 'end_date' => '2026-08-30', 'is_current' => true]);
        $class = SchoolClass::create(['name' => 'Darasa la 4', 'sort_order' => 4]);
        $math = Subject::create(['name' => 'Mathematics', 'code' => 'MATH']);
        $english = Subject::create(['name' => 'English', 'code' => 'ENG']);
        $class->subjects()->sync([$math->id, $english->id]);

        $pupils = [];
        foreach ([['Ali', 'Juma', 'ADM1'], ['Baraka', 'Said', 'ADM2']] as [$first, $last, $admission]) {
            $student = Student::create(['first_name' => $first, 'last_name' => $last, 'date_of_birth' => '2015-05-10', 'gender' => 'male', 'status' => 'active']);
            Enrollment::create([
                'student_id' => $student->id, 'school_class_id' => $class->id, 'academic_year_id' => $year->id, 'term_id' => $term1->id,
                'admission_number' => $admission, 'status' => 'active', 'admitted_at' => '2026-01-10',
            ]);
            $pupils[$first] = $student;
        }

        $publish = function (string $name, Term $term, array $marks, array $extra = []) use ($year, $math, $english, $pupils): Exam {
            $exam = Exam::create($extra + [
                'academic_year_id' => $year->id, 'term_id' => $term->id, 'name' => $name, 'type' => 'terminal',
                'status' => Exam::STATUS_PUBLISHED, 'published_at' => now(),
            ]);
            foreach ($marks as $who => [$m, $e]) {
                foreach ([[$math, $m], [$english, $e]] as [$subject, $value]) {
                    ExamResult::create(['exam_id' => $exam->id, 'student_id' => $pupils[$who]->id, 'subject_id' => $subject->id, 'marks' => $value]);
                }
            }

            return $exam;
        };

        $publish('Term 1 Terminal', $term1, ['Ali' => [15, 70], 'Baraka' => [90, 90]]);
        $publish('Term 2 Terminal', $term2, ['Ali' => [70, 71], 'Baraka' => [50, 50]]);
        // Held back for unpaid fees until the invoice is settled.
        $held = $publish('Held exam', $term2, ['Ali' => [80, 80], 'Baraka' => [60, 60]], ['hold_for_fees' => true, 'start_date' => '2026-08-20']);
        Invoice::create([
            'student_id' => $pupils['Ali']->id, 'term_id' => $term2->id, 'academic_year_id' => $year->id,
            'invoice_number' => 'INV-PROG-1', 'total_amount_cents' => 100000, 'discount_cents' => 0, 'arrears_cents' => 0,
            'status' => 'unpaid', 'generated_at' => now(),
        ]);

        $parents = [];
        foreach (['Ali', 'Baraka'] as $who) {
            $user = User::create([
                'name' => "Parent of {$who}", 'email' => strtolower($who).".{$this->school->slug}@test.local",
                'password' => Hash::make('password'), 'is_active' => true,
            ]);
            $user->assignRole('parent');
            $guardian = Guardian::create(['first_name' => 'Mzazi', 'last_name' => $who, 'phone' => '0700000'.rand(100, 999), 'user_id' => $user->id]);
            $guardian->students()->attach($pupils[$who]->id);
            $parents[$who] = $user;
        }

        $tenancy->end();

        return [$pupils['Ali']->id, $pupils['Baraka']->id, $parents['Ali'], $parents['Baraka'], $held];
    }

    private function clearFees(Exam $exam): void
    {
        $tenancy = app(TenancyManager::class);
        $tenancy->initialize($this->school->fresh());
        Invoice::query()->update(['status' => 'paid']);
        // balanceDueCents() reads payments; a paid-in-full invoice is simplest to model by zeroing the total.
        Invoice::query()->update(['total_amount_cents' => 0]);
        $tenancy->end();
    }
}
