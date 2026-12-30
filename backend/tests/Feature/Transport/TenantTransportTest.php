<?php

namespace Tests\Feature\Transport;

use App\Actions\ProvisionSchool;
use App\Models\School;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\User;
use App\Services\TenancyManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Transport in a real per-school tenant database — how production runs.
 *
 * Provisions an isolated tenant database (running the tenant migrations, so the
 * transport schema alignment is exercised for real), drives vehicles, documents
 * and fuel logs over HTTP, then drops the database and removes its central rows.
 *
 * Like TenantExamModuleTest it uses no RefreshDatabase: it needs real
 * CREATE DATABASE rights and cleans up after itself.
 */
class TenantTransportTest extends TestCase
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

    public function test_vehicles_documents_and_fuel_work_in_a_tenant_database(): void
    {
        foreach (['superadmin', 'admin', 'accountant', 'owner', 'teacher', 'parent'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $slug = 'test-trn-'.substr(md5(uniqid()), 0, 6);
        $this->school = School::create([
            'name' => 'Transport Tenant School', 'code' => 'TRN'.rand(100, 999), 'slug' => $slug,
            'level' => 'primary', 'email' => "admin.{$slug}@test.local",
        ]);

        app(ProvisionSchool::class)->execute($this->school, trialDays: 30, trialPlan: 'enterprise');
        Subscription::where('school_id', $this->school->id)->update([
            'status' => 'active', 'plan' => 'enterprise', 'starts_at' => now()->subDays(40), 'expires_at' => now()->addYear(),
        ]);

        $owner = User::create([
            'name' => 'Owner', 'email' => "owner.{$slug}@test.local", 'password' => Hash::make('password'),
            'school_id' => $this->school->id, 'is_active' => true,
        ]);
        $owner->syncRoles(['admin']);

        $this->assertTransportSchema($this->school->fresh()->database);

        $call = fn () => $this->actingAs($owner)->withHeaders(['X-School-Slug' => $slug]);

        // A vehicle can be added and edited — both failed in a tenant database before.
        $vehicle = $call()->postJson('/api/transport/vehicles', [
            'plate_number' => 'T500 TNT', 'make' => 'Toyota', 'model' => 'Coaster', 'year' => 2021,
            'capacity' => 30, 'type' => 'bus',
        ])->assertCreated()->json('id');

        $call()->putJson("/api/transport/vehicles/{$vehicle}", ['driver_name' => 'Juma'])->assertOk()->assertJsonPath('driver_name', 'Juma');
        $call()->postJson("/api/transport/vehicles/{$vehicle}/maintenance", [
            'type' => 'service', 'description' => 'Oil change', 'cost_cents' => 5000000, 'service_date' => now()->toDateString(),
        ])->assertCreated();
        $call()->getJson('/api/transport/vehicles')->assertOk()->assertJsonPath('0.plate_number', 'T500 TNT');
        $call()->getJson('/api/transport/summary')->assertOk()->assertJsonPath('total_vehicles', 1);

        // Routes and subscriptions — the tenant tables used to reject both.
        $route = $call()->postJson('/api/transport/routes', [
            'name' => 'Town route', 'start_point' => 'Kariakoo', 'end_point' => 'School', 'distance_km' => 12.5, 'monthly_fare_cents' => 5000000,
        ])->assertCreated()->json('id');
        $call()->putJson("/api/transport/routes/{$route}", ['name' => 'Town route 2'])->assertOk();
        $call()->getJson('/api/transport/routes')->assertOk()->assertJsonPath('0.name', 'Town route 2');

        $tenancy = app(TenancyManager::class);
        $tenancy->initialize($this->school->fresh());
        $pupil = Student::create(['first_name' => 'Ali', 'last_name' => 'Juma', 'status' => 'active'])->id;
        $tenancy->end();

        $sub = $call()->postJson('/api/transport/subscriptions', [
            'student_id' => $pupil, 'vehicle_id' => $vehicle, 'route_id' => $route, 'start_date' => '2026-09-01',
        ])->assertCreated()->json('id');
        $call()->getJson('/api/transport/subscriptions')->assertOk()->assertJsonCount(1);
        $call()->getJson('/api/transport/summary')->assertOk()->assertJsonPath('students_on_transport', 1);
        $call()->deleteJson("/api/transport/subscriptions/{$sub}")->assertNoContent();
        $call()->getJson('/api/transport/subscriptions')->assertOk()->assertJsonCount(0);

        // Documents and the alert list.
        $call()->postJson("/api/transport/vehicles/{$vehicle}/documents", [
            'type' => 'insurance', 'provider' => 'Jubilee', 'expiry_date' => now()->addDays(9)->toDateString(),
        ])->assertCreated()->assertJsonPath('data.status', 'expiring');

        $alerts = $call()->getJson('/api/transport/documents/alerts')->assertOk()->json('data');
        $this->assertSame(1, $alerts['counts']['expiring']);
        $this->assertSame(1, $alerts['counts']['missing']);   // no road licence yet

        // Fuel logs, with consumption and the odometer rule.
        foreach ([[1000, 40, '2026-08-01'], [1400, 40, '2026-08-08']] as [$km, $litres, $date]) {
            $call()->postJson("/api/transport/vehicles/{$vehicle}/fuel", [
                'fuelled_on' => $date, 'litres' => $litres, 'cost_cents' => 1000000, 'odometer_km' => $km,
            ])->assertCreated();
        }
        $call()->postJson("/api/transport/vehicles/{$vehicle}/fuel", [
            'fuelled_on' => '2026-08-09', 'litres' => 10, 'cost_cents' => 100, 'odometer_km' => 900,
        ])->assertUnprocessable()->assertJsonPath('code', 'ODOMETER_TOO_LOW');

        $fuel = $call()->getJson("/api/transport/vehicles/{$vehicle}/fuel")->assertOk();
        $this->assertEquals(10, $fuel->json('data.0.km_per_litre'));
        $this->assertEquals(10, $fuel->json('summary.avg_km_per_litre'));

        // The daily job notifies from inside the tenant database.
        Artisan::call('transport:document-alerts');

        $tenancy = app(TenancyManager::class);
        $tenancy->initialize($this->school->fresh());
        $notices = DB::connection('tenant')->table('school_notifications')->where('type', 'vehicle_document_expiry')->count();
        $tenancy->end();

        $this->assertSame(2, $notices);   // owner + accountant
    }

    /** The tenant migration must give the tenant tables the shape the models expect. */
    private function assertTransportSchema(string $database): void
    {
        $columns = fn (string $table) => collect(DB::connection('mysql')->select(
            'SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [$database, $table],
        ))->pluck('name');

        foreach (['plate_number', 'year', 'type', 'driver_name', 'driver_phone', 'color', 'notes'] as $column) {
            $this->assertTrue($columns('vehicles')->contains($column), "vehicles.{$column}");
        }
        foreach (['service_date', 'next_service_date', 'odometer_km', 'recorded_by', 'type'] as $column) {
            $this->assertTrue($columns('vehicle_maintenance')->contains($column), "vehicle_maintenance.{$column}");
        }
        foreach (['start_point', 'end_point', 'distance_km', 'estimated_minutes', 'monthly_fare_cents'] as $column) {
            $this->assertTrue($columns('vehicle_routes')->contains($column), "vehicle_routes.{$column}");
        }
        foreach (['start_date', 'end_date', 'notes'] as $column) {
            $this->assertTrue($columns('student_transport_subscriptions')->contains($column), "student_transport_subscriptions.{$column}");
        }
        $this->assertTrue($columns('vehicle_documents')->contains('last_alert_stage'));
        $this->assertTrue($columns('fuel_logs')->contains('odometer_km'));
    }
}
