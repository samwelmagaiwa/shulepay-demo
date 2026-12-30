<?php

namespace Tests\Feature;

use App\Actions\ProvisionSchool;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Enrollment;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\Term;
use App\Models\User;
use App\Services\TenancyManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A school database provisioned from the old base migration is missing columns the app writes.
 * This puts a fresh school back into that shape, runs the repair migration and then uses the
 * app over HTTP, in tenant mode, the way production runs.
 *
 * Needs real CREATE DATABASE rights and cleans up after itself.
 */
class TenantDriftRepairTest extends TestCase
{
    private const MIGRATION = '2026_12_30_100000_repair_drifted_tenant_schemas';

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

    public function test_an_old_school_database_works_again_after_the_repair(): void
    {
        [$accountant, $class, $year, $term] = $this->provision();

        $this->inTenant(function () {
            $this->putBackIntoOldShape();
            $this->insertOldRows();
            $this->runRepair();
            // Running it twice must be harmless: DDL is not transactional, so a retry is normal.
            $this->runRepair();

            $student = DB::table('students')->where('id', 1)->first();
            $this->assertSame('Old Pupil', $student->name);
            $this->assertSame('asthma', $student->medical_conditions);
            $this->assertSame('BC-9', $student->birth_certificate_no);

            $rows = DB::table('student_transport_subscriptions')->orderBy('id')->get();
            $this->assertSame([1, 1], $rows->pluck('route_id')->all());
            $this->assertSame([1, 1], $rows->pluck('vehicle_id')->all());
            $this->assertEquals([1, 0], $rows->pluck('is_active')->all());
        });

        $api = fn () => $this->actingAs($accountant)->withHeaders(['X-School-Slug' => $this->school->slug]);

        // A new pupil, with the address and health fields that used to be unknown columns.
        $api()->postJson('/api/students/register', [
            'first_name' => 'Neema', 'last_name' => 'Juma', 'gender' => 'female', 'date_of_birth' => '2016-02-01',
            'status' => 'active', 'school_class_id' => $class, 'academic_year_id' => $year, 'term_id' => $term,
            'enrollment_date' => '2026-01-10', 'region' => 'Mara', 'district' => 'Tarime', 'ward' => 'Sabasaba',
            'street' => 'Kati', 'allergies' => 'none', 'total_tuition_fee_cents' => 100000000,
            'guardians' => [['full_name' => 'Mzazi Juma', 'relationship' => 'mother', 'phone' => '0700000001']],
        ])->assertSuccessful();

        // Transport: every screen that used to fail.
        $vehicle = $api()->postJson('/api/transport/vehicles', [
            'plate_number' => 'T 100 ABC', 'make' => 'Toyota', 'model' => 'Coaster', 'year' => 2020, 'capacity' => 30, 'type' => 'bus',
        ])->assertSuccessful()->json('id') ?? 0;
        $vehicle = $vehicle ?: $api()->getJson('/api/transport/vehicles')->json('data.1.id');
        $api()->getJson('/api/transport/vehicles')->assertOk();
        $api()->postJson('/api/transport/routes', ['name' => 'Mjini', 'start_point' => 'A', 'end_point' => 'B', 'monthly_fare_cents' => 1500000])->assertSuccessful();
        $api()->postJson('/api/transport/subscriptions', [
            'student_id' => 1, 'vehicle_id' => 1, 'route_id' => 1, 'direction' => 'both', 'start_date' => '2026-02-01',
        ])->assertSuccessful();
        $api()->getJson('/api/transport/subscriptions')->assertOk();
        $api()->getJson('/api/transport/summary')->assertOk();

        // The fee lock, in tenant mode.
        $payload = ['confirm' => true, 'tiers' => ['std_4_6' => [['category' => 'hostel', 'amount_cents' => 125000000]]]];
        $api()->putJson('/api/primary-fee-categories', $payload)->assertForbidden();
        $api()->postJson('/api/primary-fee-categories/unlock', ['password' => 'wrong'])->assertUnprocessable();
        $api()->postJson('/api/primary-fee-categories/unlock', ['password' => 'secret-password'])->assertOk();
        $api()->putJson('/api/primary-fee-categories', $payload)->assertOk();

        $this->inTenant(function () {
            $this->assertSame(2, Student::count());
            $this->assertSame(1, Enrollment::where('student_id', '!=', 1)->whereNotNull('admission_number')->count());
            $this->assertSame(1, AuditLog::where('action', 'primary_fees.updated')->count());
        });
    }

    public function test_one_broken_school_does_not_stop_the_others_being_migrated(): void
    {
        // Longer than a database name may be, so this school can never be migrated.
        $broken = School::create([
            'name' => 'Broken School', 'code' => 'BRK'.rand(100, 999), 'slug' => 'test-broken-'.substr(md5(uniqid()), 0, 6),
            'level' => 'primary', 'database' => str_repeat('x', 70), 'is_provisioned' => true,
        ]);
        $this->provision();

        try {
            $this->artisan('tenant:migrate')
                ->expectsOutputToContain('Migration failed for Broken School')
                ->expectsOutputToContain('Done: Drift School')
                ->assertFailed();
            $this->assertFalse(app(TenancyManager::class)->isInitialized());
        } finally {
            $broken->forceDelete();
        }
    }

    /** @return array{0: User, 1: int, 2: int, 3: int} */
    private function provision(): array
    {
        foreach (['superadmin', 'admin', 'accountant', 'owner', 'teacher', 'parent'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $slug = 'test-drift-'.substr(md5(uniqid()), 0, 6);
        $this->school = School::create([
            'name' => 'Drift School', 'code' => 'DRF'.rand(100, 999), 'slug' => $slug,
            'level' => 'primary', 'email' => "admin.{$slug}@test.local",
        ]);
        app(ProvisionSchool::class)->execute($this->school, trialDays: 30, trialPlan: 'enterprise');
        Subscription::where('school_id', $this->school->id)->firstOrFail()
            ->update(['status' => 'active', 'plan' => 'enterprise', 'starts_at' => now()->subDay(), 'expires_at' => now()->addYear()]);

        return $this->inTenant(function () {
            $year = AcademicYear::create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_current' => true]);
            $term = Term::create(['academic_year_id' => $year->id, 'name' => 'Muhula 1', 'number' => 1, 'start_date' => '2026-01-01', 'end_date' => '2026-12-30', 'is_current' => true]);
            $class = SchoolClass::create(['name' => 'Darasa la 4', 'sort_order' => 4]);

            $accountant = User::create([
                'name' => 'Mhasibu', 'email' => "acc.{$this->school->slug}@test.local",
                'password' => Hash::make('secret-password'), 'is_active' => true,
            ]);
            $accountant->assignRole('accountant');

            return [$accountant, $class->id, $year->id, $term->id];
        });
    }

    private function inTenant(callable $work): mixed
    {
        $tenancy = app(TenancyManager::class);
        $tenancy->initialize($this->school->fresh());
        try {
            return $work();
        } finally {
            $tenancy->end();
        }
    }

    /** Undo the later edits to the base migration: the shape existing schools still had. */
    private function putBackIntoOldShape(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn(['birth_certificate_no', 'allergies', 'medical_conditions', 'region', 'district', 'ward', 'street', 'place']);
            $table->string('name');
            $table->string('admission_number')->unique();
            $table->string('birth_certificate_number')->nullable();
            $table->text('medical_notes')->nullable();
        });
        Schema::table('guardian_student', fn (Blueprint $table) => $table->dropColumn(['relation', 'receives_sms']));
        Schema::table('student_transport_subscriptions', function (Blueprint $table) {
            $table->dropForeign(['vehicle_id']);
            $table->dropForeign(['route_id']);
            $table->dropColumn(['vehicle_id', 'route_id', 'direction', 'is_active']);
            $table->foreignId('vehicle_route_id')->constrained('vehicle_routes')->cascadeOnDelete();
        });
        Schema::table('refunds', fn (Blueprint $table) => $table->unsignedBigInteger('payment_id')->nullable(false)->change());
        Schema::table('inventory_items', fn (Blueprint $table) => $table->integer('quantity')->default(0)->change());
        DB::table('migrations')->where('migration', self::MIGRATION)->delete();
    }

    private function insertOldRows(): void
    {
        DB::table('students')->insert(['id' => 1, 'first_name' => 'Old', 'last_name' => 'Pupil', 'name' => 'Old Pupil', 'admission_number' => 'A/1', 'medical_notes' => 'asthma', 'birth_certificate_number' => 'BC-9']);
        DB::table('vehicles')->insert(['id' => 1, 'plate_number' => 'T1']);
        DB::table('vehicle_routes')->insert(['id' => 1, 'vehicle_id' => 1, 'name' => 'R']);
        DB::table('student_transport_subscriptions')->insert([
            ['id' => 1, 'student_id' => 1, 'vehicle_route_id' => 1, 'status' => 'active'],
            ['id' => 2, 'student_id' => 1, 'vehicle_route_id' => 1, 'status' => 'cancelled'],
        ]);
    }

    private function runRepair(): void
    {
        DB::table('migrations')->where('migration', self::MIGRATION)->delete();
        $this->artisan('migrate', ['--path' => 'database/migrations/tenant', '--force' => true])->assertSuccessful();
    }
}
