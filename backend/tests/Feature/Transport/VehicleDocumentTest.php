<?php

namespace Tests\Feature\Transport;

use App\Models\SchoolNotification;
use App\Models\VehicleDocument;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;

class VehicleDocumentTest extends TransportTestCase
{
    private function addDoc($vehicle, string $type, int $daysFromNow, array $extra = []): VehicleDocument
    {
        return $vehicle->documents()->create($extra + ['type' => $type, 'expiry_date' => now()->addDays($daysFromNow)->toDateString()]);
    }

    private function url(string $suffix = '', $vehicle = null): string
    {
        return '/api/transport/vehicles/'.($vehicle ?? $this->bus)->id.'/documents'.$suffix;
    }

    // ── recording documents ──────────────────────────────────────────────────

    public function test_an_accountant_can_record_a_document_and_gets_its_live_status(): void
    {
        $this->actingAsRole('accountant')
            ->postJson($this->url(), $this->docPayload(['expiry_date' => now()->addDays(10)->toDateString()]))
            ->assertCreated()
            ->assertJsonPath('data.type', 'insurance')
            ->assertJsonPath('data.days_left', 10)
            ->assertJsonPath('data.status', 'expiring')
            ->assertJsonPath('data.plate_number', 'T111 AAA');
    }

    public function test_the_status_follows_the_expiry_date(): void
    {
        $this->actingAsRole('admin');

        foreach ([[-1, 'expired'], [0, 'expiring'], [30, 'expiring'], [31, 'valid']] as [$days, $status]) {
            $this->postJson($this->url(), $this->docPayload(['expiry_date' => now()->addDays($days)->toDateString()]))
                ->assertCreated()->assertJsonPath('data.status', $status);
        }
    }

    public function test_validation_explains_what_is_wrong(): void
    {
        $this->actingAsRole('accountant');

        $this->postJson($this->url(), ['type' => 'insurance'])
            ->assertUnprocessable()->assertJsonValidationErrors(['expiry_date']);

        $this->postJson($this->url(), $this->docPayload(['type' => 'parking_ticket']))
            ->assertUnprocessable()->assertJsonValidationErrors(['type']);

        $this->postJson($this->url(), $this->docPayload(['issue_date' => '2026-06-01', 'expiry_date' => '2026-05-01']))
            ->assertUnprocessable()->assertJsonPath('errors.expiry_date.0', 'The expiry date cannot be before the issue date.');

        $this->postJson($this->url(), $this->docPayload(['cost_cents' => -5]))
            ->assertUnprocessable()->assertJsonValidationErrors(['cost_cents']);
    }

    public function test_documents_are_listed_soonest_expiry_first(): void
    {
        $this->addDoc($this->bus, 'insurance', 200);
        $this->addDoc($this->bus, 'road_licence', 5);

        $response = $this->actingAsRole('accountant')->getJson($this->url())->assertOk();

        $this->assertSame(['road_licence', 'insurance'], collect($response->json('data'))->pluck('type')->all());
    }

    public function test_a_document_can_be_updated_and_deleted(): void
    {
        $doc = $this->addDoc($this->bus, 'insurance', 20);
        $this->actingAsRole('accountant');

        $this->putJson("/api/transport/documents/{$doc->id}", $this->docPayload(['expiry_date' => now()->addYear()->toDateString(), 'provider' => 'Britam']))
            ->assertOk()->assertJsonPath('data.provider', 'Britam')->assertJsonPath('data.status', 'valid');

        $this->deleteJson("/api/transport/documents/{$doc->id}")->assertOk();
        $this->assertSame(0, VehicleDocument::count());
    }

    public function test_changing_the_expiry_date_restarts_the_alert_cycle(): void
    {
        $doc = $this->addDoc($this->bus, 'insurance', 5, ['last_alert_stage' => 7]);
        $this->actingAsRole('accountant');

        $this->putJson("/api/transport/documents/{$doc->id}", $this->docPayload(['expiry_date' => $doc->expiry_date->toDateString()]))->assertOk();
        $this->assertSame(7, $doc->fresh()->last_alert_stage);

        $this->putJson("/api/transport/documents/{$doc->id}", $this->docPayload(['expiry_date' => now()->addYear()->toDateString()]))->assertOk();
        $this->assertNull($doc->fresh()->last_alert_stage);
    }

    // ── the alerts list ──────────────────────────────────────────────────────

    public function test_alerts_list_expired_expiring_and_missing_documents(): void
    {
        $this->addDoc($this->bus, 'insurance', -3);
        $this->addDoc($this->bus, 'road_licence', 12);
        $this->addDoc($this->bus, 'inspection', 300);   // valid: not an alert
        $second = $this->makeVehicle($this->school, 'T222 BBB');   // no documents at all

        $alerts = $this->actingAsRole('accountant')->getJson('/api/transport/documents/alerts')->assertOk()->json('data');

        $this->assertSame(1, $alerts['counts']['expired']);
        $this->assertSame(1, $alerts['counts']['expiring']);
        $this->assertSame('insurance', $alerts['expired'][0]['type']);
        $this->assertSame(-3, $alerts['expired'][0]['days_left']);
        $this->assertSame('road_licence', $alerts['expiring'][0]['type']);

        $missing = collect($alerts['missing']);
        $this->assertTrue($missing->contains(fn ($m) => $m['vehicle_id'] === $second->id && $m['type'] === 'insurance'));
        $this->assertTrue($missing->contains(fn ($m) => $m['vehicle_id'] === $second->id && $m['type'] === 'road_licence'));
        $this->assertFalse($missing->contains(fn ($m) => $m['vehicle_id'] === $this->bus->id && $m['type'] === 'insurance'));
    }

    public function test_a_renewed_document_stops_the_old_one_raising_alerts(): void
    {
        $this->addDoc($this->bus, 'insurance', -40);      // last year's policy
        $this->addDoc($this->bus, 'insurance', 330);      // this year's
        $this->addDoc($this->bus, 'road_licence', 100);

        $alerts = $this->actingAsRole('accountant')->getJson('/api/transport/documents/alerts')->json('data');

        $this->assertSame(0, $alerts['counts']['expired']);
        $this->assertSame(0, $alerts['counts']['total']);
    }

    public function test_retired_vehicles_raise_no_alerts(): void
    {
        $retired = $this->makeVehicle($this->school, 'T333 CCC', ['status' => 'retired']);
        $this->addDoc($retired, 'insurance', -100);

        $alerts = $this->actingAsRole('accountant')->getJson('/api/transport/documents/alerts')->json('data');

        $this->assertFalse(collect($alerts['expired'])->contains('vehicle_id', $retired->id));
        $this->assertFalse(collect($alerts['missing'])->contains('vehicle_id', $retired->id));
    }

    // ── isolation and access ─────────────────────────────────────────────────

    public function test_another_schools_vehicles_and_documents_are_invisible(): void
    {
        $foreignDoc = $this->addDoc($this->otherBus, 'insurance', -10);
        $this->actingAsRole('accountant');

        $this->getJson($this->url('', $this->otherBus))->assertNotFound();
        $this->postJson($this->url('', $this->otherBus), $this->docPayload())->assertNotFound();
        $this->putJson("/api/transport/documents/{$foreignDoc->id}", $this->docPayload())->assertNotFound();
        $this->deleteJson("/api/transport/documents/{$foreignDoc->id}")->assertNotFound();

        $alerts = $this->getJson('/api/transport/documents/alerts')->json('data');
        $this->assertFalse(collect($alerts['expired'])->contains('vehicle_id', $this->otherBus->id));
        $this->assertSame(1, VehicleDocument::count());
    }

    public function test_only_finance_staff_may_use_the_document_endpoints(): void
    {
        foreach (['teacher_pri', 'parent', 'head_teacher'] as $role) {
            $this->actingAsRole($role)->getJson($this->url())->assertForbidden();
            $this->postJson($this->url(), $this->docPayload())->assertForbidden();
        }

        // Signed out entirely.
        $this->flushHeaders();
        Auth::forgetGuards();
        $this->getJson('/api/transport/documents/alerts')->assertUnauthorized();
    }

    // ── the daily notification job ───────────────────────────────────────────

    private function notices(): int
    {
        return SchoolNotification::where('type', 'vehicle_document_expiry')->where('school_id', $this->school->id)->count();
    }

    public function test_the_daily_job_announces_each_stage_once_to_owner_and_accountant(): void
    {
        $doc = $this->addDoc($this->bus, 'insurance', 25);

        Artisan::call('transport:document-alerts');
        $this->assertSame(2, $this->notices());   // admin + accountant, stage 30
        $this->assertSame(30, $doc->fresh()->last_alert_stage);

        Artisan::call('transport:document-alerts');
        $this->assertSame(2, $this->notices());   // nothing new today

        $doc->update(['expiry_date' => now()->addDays(6)->toDateString()]);
        Artisan::call('transport:document-alerts');
        $this->assertSame(4, $this->notices());   // stage 7
        $this->assertSame(7, $doc->fresh()->last_alert_stage);

        $doc->update(['expiry_date' => now()->subDay()->toDateString()]);
        Artisan::call('transport:document-alerts');
        $this->assertSame(6, $this->notices());   // expired
        $this->assertSame(0, $doc->fresh()->last_alert_stage);

        Artisan::call('transport:document-alerts');
        $this->assertSame(6, $this->notices());   // never repeats

        $roles = SchoolNotification::where('type', 'vehicle_document_expiry')->pluck('recipient_role')->unique()->sort()->values()->all();
        $this->assertSame(['accountant', 'admin'], $roles);
    }

    public function test_the_daily_job_ignores_documents_that_are_not_close_to_expiry(): void
    {
        $this->addDoc($this->bus, 'insurance', 200);

        Artisan::call('transport:document-alerts');

        $this->assertSame(0, $this->notices());
    }

    public function test_a_school_only_hears_about_its_own_vehicles(): void
    {
        $this->addDoc($this->otherBus, 'insurance', 3);

        Artisan::call('transport:document-alerts');

        $this->assertSame(0, $this->notices());
        $this->assertSame(2, SchoolNotification::where('school_id', $this->otherSchool->id)->count());
    }
}
