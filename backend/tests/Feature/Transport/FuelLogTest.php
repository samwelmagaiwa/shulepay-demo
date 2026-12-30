<?php

namespace Tests\Feature\Transport;

use App\Models\FuelLog;

class FuelLogTest extends TransportTestCase
{
    private function url(string $suffix = '', $vehicle = null): string
    {
        return '/api/transport/vehicles/'.($vehicle ?? $this->bus)->id.'/fuel'.$suffix;
    }

    private function log($vehicle, string $date, int $km, float $litres, int $costCents = 1000000, bool $full = true): FuelLog
    {
        return $vehicle->fuelLogs()->create([
            'fuelled_on' => $date, 'litres' => $litres, 'cost_cents' => $costCents, 'odometer_km' => $km, 'full_tank' => $full,
        ]);
    }

    // ── recording ────────────────────────────────────────────────────────────

    public function test_a_refuel_can_be_recorded(): void
    {
        $this->actingAsRole('accountant')
            ->postJson($this->url(), $this->fuelPayload())
            ->assertCreated()
            ->assertJsonPath('data.litres', 40)
            ->assertJsonPath('data.full_tank', true)
            ->assertJsonPath('data.price_per_litre_cents', 300000);

        $this->assertSame(1, FuelLog::count());
    }

    public function test_a_fill_is_a_full_tank_unless_the_form_says_otherwise(): void
    {
        $this->actingAsRole('accountant');

        $this->postJson($this->url(), $this->fuelPayload(['full_tank' => false]))->assertCreated()->assertJsonPath('data.full_tank', false);
        $this->postJson($this->url(), $this->fuelPayload(['odometer_km' => 1100]))->assertCreated()->assertJsonPath('data.full_tank', true);
    }

    public function test_validation_explains_what_is_wrong(): void
    {
        $this->actingAsRole('accountant');

        $this->postJson($this->url(), [])->assertUnprocessable()
            ->assertJsonValidationErrors(['fuelled_on', 'litres', 'cost_cents', 'odometer_km']);

        $this->postJson($this->url(), $this->fuelPayload(['litres' => 0]))
            ->assertUnprocessable()->assertJsonPath('errors.litres.0', 'The litres must be more than zero.');

        $this->postJson($this->url(), $this->fuelPayload(['fuelled_on' => now()->addDay()->toDateString()]))
            ->assertUnprocessable()->assertJsonPath('errors.fuelled_on.0', 'The refuel date cannot be in the future.');

        $this->postJson($this->url(), $this->fuelPayload(['cost_cents' => -1]))->assertUnprocessable()->assertJsonValidationErrors('cost_cents');
        $this->postJson($this->url(), $this->fuelPayload(['odometer_km' => -5]))->assertUnprocessable()->assertJsonValidationErrors('odometer_km');
        $this->postJson($this->url(), $this->fuelPayload(['litres' => 'lots']))->assertUnprocessable()->assertJsonValidationErrors('litres');

        $this->assertSame(0, FuelLog::count());
    }

    // ── the odometer only goes up ────────────────────────────────────────────

    public function test_an_odometer_lower_than_an_earlier_reading_is_refused(): void
    {
        $this->log($this->bus, '2026-08-01', 5000, 40);
        $this->actingAsRole('accountant');

        $this->postJson($this->url(), $this->fuelPayload(['fuelled_on' => '2026-08-10', 'odometer_km' => 4900]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'ODOMETER_TOO_LOW')
            ->assertJsonPath('details.previous_km', 5000);

        $this->assertSame(1, FuelLog::count());
    }

    public function test_an_odometer_higher_than_a_later_reading_is_refused(): void
    {
        $this->log($this->bus, '2026-08-20', 5000, 40);
        $this->actingAsRole('accountant');

        $this->postJson($this->url(), $this->fuelPayload(['fuelled_on' => '2026-08-10', 'odometer_km' => 5200]))
            ->assertUnprocessable()->assertJsonPath('code', 'ODOMETER_TOO_HIGH')->assertJsonPath('details.next_km', 5000);
    }

    public function test_an_entry_between_two_others_is_accepted(): void
    {
        $this->log($this->bus, '2026-08-01', 5000, 40);
        $this->log($this->bus, '2026-08-20', 5800, 40);
        $this->actingAsRole('accountant');

        $this->postJson($this->url(), $this->fuelPayload(['fuelled_on' => '2026-08-10', 'odometer_km' => 5400]))->assertCreated();
    }

    public function test_editing_a_log_does_not_clash_with_itself(): void
    {
        $this->log($this->bus, '2026-08-01', 5000, 40);
        $mine = $this->log($this->bus, '2026-08-10', 5400, 40);
        $this->actingAsRole('accountant');

        $this->putJson("/api/transport/fuel/{$mine->id}", $this->fuelPayload(['fuelled_on' => '2026-08-10', 'odometer_km' => 5450, 'litres' => 42]))
            ->assertOk()->assertJsonPath('data.litres', 42);

        $this->putJson("/api/transport/fuel/{$mine->id}", $this->fuelPayload(['fuelled_on' => '2026-08-10', 'odometer_km' => 4000]))
            ->assertUnprocessable()->assertJsonPath('code', 'ODOMETER_TOO_LOW');
    }

    // ── consumption ──────────────────────────────────────────────────────────

    public function test_consumption_uses_the_full_tank_method(): void
    {
        $this->log($this->bus, '2026-08-01', 1000, 40, 1000000);            // baseline fill
        $this->log($this->bus, '2026-08-08', 1400, 40, 1000000);            // 400 km / 40 L = 10
        $this->log($this->bus, '2026-08-15', 1500, 10, 250000, false);      // partial: no figure
        $this->log($this->bus, '2026-08-22', 1700, 30, 750000);             // 300 km / (10 + 30) L = 7.5

        $data = $this->actingAsRole('accountant')->getJson($this->url())->assertOk()->json();
        $byDate = collect($data['data'])->keyBy('fuelled_on');

        $this->assertNull($byDate['2026-08-01']['km_per_litre']);
        $this->assertEquals(10, $byDate['2026-08-08']['km_per_litre']);
        $this->assertNull($byDate['2026-08-15']['km_per_litre']);
        $this->assertEquals(7.5, $byDate['2026-08-22']['km_per_litre']);

        // Newest first.
        $this->assertSame('2026-08-22', $data['data'][0]['fuelled_on']);

        // Weighted: (400 + 300 km) / (40 + 40 L) = 8.75; fuel of the measured stretches 1.75m TZS-cents over 700 km.
        $this->assertSame(4, $data['summary']['fills']);
        $this->assertEquals(120, $data['summary']['litres']);
        $this->assertEquals(8.75, $data['summary']['avg_km_per_litre']);
        $this->assertSame(700, $data['summary']['km_driven']);
        $this->assertSame((int) round(2000000 / 700), $data['summary']['cost_per_km_cents']);
    }

    public function test_a_single_fill_has_no_consumption_figure(): void
    {
        $this->log($this->bus, '2026-08-01', 1000, 40);

        $summary = $this->actingAsRole('accountant')->getJson($this->url())->json('summary');

        $this->assertSame(1, $summary['fills']);
        $this->assertNull($summary['avg_km_per_litre']);
        $this->assertNull($summary['km_driven']);
    }

    public function test_the_period_filter_limits_rows_and_totals(): void
    {
        $this->log($this->bus, '2026-07-10', 1000, 40);
        $this->log($this->bus, '2026-08-10', 1400, 40);
        $this->log($this->bus, '2026-09-10', 1800, 40);

        $data = $this->actingAsRole('accountant')->getJson($this->url('?from=2026-08-01&to=2026-08-31'))->assertOk()->json();

        $this->assertCount(1, $data['data']);
        $this->assertSame('2026-08-10', $data['data'][0]['fuelled_on']);
        $this->assertSame(1, $data['summary']['fills']);
        $this->assertEquals(10, $data['data'][0]['km_per_litre']);   // still measured from the July fill

        $this->getJson($this->url('?from=2026-09-01&to=2026-08-01'))->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    public function test_the_fleet_summary_totals_every_vehicle(): void
    {
        $second = $this->makeVehicle($this->school, 'T222 BBB');
        $this->log($this->bus, '2026-08-01', 1000, 40, 1000000);
        $this->log($second, '2026-08-02', 500, 20, 600000);
        $this->log($this->otherBus, '2026-08-02', 500, 99, 9999999);   // another school

        $data = $this->actingAsRole('accountant')->getJson('/api/transport/fuel/summary')->assertOk()->json('data');

        $this->assertSame(2, $data['total']['fills']);
        $this->assertEquals(60, $data['total']['litres']);
        $this->assertSame(1600000, $data['total']['cost_cents']);
        $this->assertCount(2, $data['vehicles']);
    }

    // ── delete, isolation, access ────────────────────────────────────────────

    public function test_a_log_can_be_deleted(): void
    {
        $log = $this->log($this->bus, '2026-08-01', 1000, 40);

        $this->actingAsRole('accountant')->deleteJson("/api/transport/fuel/{$log->id}")->assertOk();

        $this->assertSame(0, FuelLog::count());
    }

    public function test_another_schools_vehicle_and_logs_are_invisible(): void
    {
        $foreign = $this->log($this->otherBus, '2026-08-01', 1000, 40);
        $this->actingAsRole('accountant');

        $this->getJson($this->url('', $this->otherBus))->assertNotFound();
        $this->postJson($this->url('', $this->otherBus), $this->fuelPayload())->assertNotFound();
        $this->putJson("/api/transport/fuel/{$foreign->id}", $this->fuelPayload())->assertNotFound();
        $this->deleteJson("/api/transport/fuel/{$foreign->id}")->assertNotFound();

        $this->assertSame(1, FuelLog::count());
    }

    public function test_only_finance_staff_may_use_the_fuel_endpoints(): void
    {
        foreach (['teacher_pri', 'parent', 'academic_pri'] as $role) {
            $this->actingAsRole($role)->getJson($this->url())->assertForbidden();
            $this->postJson($this->url(), $this->fuelPayload())->assertForbidden();
        }
    }
}
