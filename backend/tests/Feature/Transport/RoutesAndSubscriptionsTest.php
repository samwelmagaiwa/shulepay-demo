<?php

namespace Tests\Feature\Transport;

use App\Models\Student;
use App\Models\StudentTransportSubscription;
use App\Models\VehicleRoute;

class RoutesAndSubscriptionsTest extends TransportTestCase
{
    private function routePayload(array $overrides = []): array
    {
        return $overrides + ['name' => 'Town route', 'start_point' => 'Kariakoo', 'end_point' => 'School', 'distance_km' => 12.5, 'monthly_fare_cents' => 5000000];
    }

    private function pupil(): Student
    {
        return Student::create(['first_name' => 'Ali', 'last_name' => 'Juma', 'status' => 'active']);
    }

    public function test_a_route_can_be_created_updated_and_listed_for_this_school_only(): void
    {
        VehicleRoute::create($this->routePayload(['name' => 'Foreign route', 'school_id' => $this->otherSchool->id]));

        $this->actingAsRole('accountant');
        $id = $this->postJson('/api/transport/routes', $this->routePayload())->assertCreated()->json('id');
        $this->putJson("/api/transport/routes/{$id}", ['name' => 'Town route 2'])->assertOk()->assertJsonPath('name', 'Town route 2');

        $names = collect($this->getJson('/api/transport/routes')->assertOk()->json())->pluck('name')->all();
        $this->assertSame(['Town route 2'], $names);
    }

    public function test_a_pupil_can_be_subscribed_and_unsubscribed(): void
    {
        $pupil = $this->pupil();
        $this->actingAsRole('accountant');

        $sub = $this->postJson('/api/transport/subscriptions', [
            'student_id' => $pupil->id, 'vehicle_id' => $this->bus->id, 'start_date' => '2026-09-01',
        ])->assertCreated()->json('id');

        $this->assertCount(1, $this->getJson('/api/transport/subscriptions')->assertOk()->json());

        $this->deleteJson("/api/transport/subscriptions/{$sub}")->assertNoContent();
        $this->assertCount(0, $this->getJson('/api/transport/subscriptions')->json());
    }

    public function test_subscribing_to_another_schools_vehicle_or_route_is_refused(): void
    {
        $pupil = $this->pupil();
        $foreignRoute = VehicleRoute::create($this->routePayload(['school_id' => $this->otherSchool->id]));
        $this->actingAsRole('accountant');

        $this->postJson('/api/transport/subscriptions', [
            'student_id' => $pupil->id, 'vehicle_id' => $this->otherBus->id, 'start_date' => '2026-09-01',
        ])->assertNotFound();

        $this->postJson('/api/transport/subscriptions', [
            'student_id' => $pupil->id, 'vehicle_id' => $this->bus->id, 'route_id' => $foreignRoute->id, 'start_date' => '2026-09-01',
        ])->assertNotFound();

        $this->assertSame(0, StudentTransportSubscription::count());
    }

    public function test_another_schools_subscription_cannot_be_ended(): void
    {
        $sub = StudentTransportSubscription::create([
            'student_id' => $this->pupil()->id, 'vehicle_id' => $this->otherBus->id, 'start_date' => '2026-09-01', 'is_active' => true,
        ]);

        $this->actingAsRole('accountant')->deleteJson("/api/transport/subscriptions/{$sub->id}")->assertNotFound();

        $this->assertTrue($sub->fresh()->is_active);
    }
}
