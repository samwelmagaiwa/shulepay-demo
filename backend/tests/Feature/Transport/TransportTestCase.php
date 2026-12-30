<?php

namespace Tests\Feature\Transport;

use App\Enums\UserRole;
use App\Models\School;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Shared world for the transport tests: one school with a bus, plus a second
 * school and bus whose data must never leak into the first.
 */
abstract class TransportTestCase extends TestCase
{
    use RefreshDatabase;

    protected School $school;

    protected School $otherSchool;

    protected Vehicle $bus;

    protected Vehicle $otherBus;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (UserRole::all() as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->school = School::create(['name' => 'Msingi', 'code' => 'MSG', 'slug' => 'msingi', 'level' => 'primary']);
        $this->otherSchool = School::create(['name' => 'Sekondari', 'code' => 'SEK', 'slug' => 'sekondari', 'level' => 'secondary']);

        $this->bus = $this->makeVehicle($this->school, 'T111 AAA');
        $this->otherBus = $this->makeVehicle($this->otherSchool, 'T999 ZZZ');
    }

    protected function makeVehicle(School $school, string $plate, array $overrides = []): Vehicle
    {
        return Vehicle::create($overrides + [
            'school_id' => $school->id, 'plate_number' => $plate, 'make' => 'Toyota', 'model' => 'Coaster',
            'year' => 2020, 'capacity' => 30, 'type' => 'bus', 'status' => 'active',
        ]);
    }

    /** Act as a new user with the given role in the given school (default: the main one). */
    protected function actingAsRole(string $role, ?School $school = null): static
    {
        $user = User::factory()->create(['school_id' => ($school ?? $this->school)->id]);
        $user->assignRole($role);

        // The auth guard and the bound active school are cached for the life of the
        // test's application, so switching user mid-test needs both cleared.
        Auth::forgetGuards();
        app()->forgetInstance('active_school');

        return $this->withToken($user->createToken('t')->plainTextToken);
    }

    protected function docPayload(array $overrides = []): array
    {
        return $overrides + ['type' => 'insurance', 'provider' => 'Jubilee', 'reference_number' => 'POL-1', 'expiry_date' => now()->addYear()->toDateString()];
    }

    protected function fuelPayload(array $overrides = []): array
    {
        return $overrides + ['fuelled_on' => now()->subDay()->toDateString(), 'litres' => 40, 'cost_cents' => 12000000, 'odometer_km' => 1000, 'station' => 'Puma'];
    }
}
