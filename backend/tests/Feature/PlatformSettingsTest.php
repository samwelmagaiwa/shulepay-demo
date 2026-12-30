<?php

namespace Tests\Feature;

use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\Agreements\AgreementContract;
use App\Services\PlatformProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The superadmin's company details: who may change them, what is accepted, where they show up. */
class PlatformSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/superadmin/platform-settings';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['superadmin', 'admin', 'accountant'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        config(['agreements.provider.address' => 'Tanzania', 'agreements.provider.phone' => '', 'agreements.provider.email' => '', 'agreements.provider.tin' => '', 'agreements.payment_due_days' => 7]);
    }

    private function user(string $role): User
    {
        $u = User::create(['name' => ucfirst($role), 'email' => $role.uniqid().'@ps-test.local', 'password' => Hash::make('password'), 'is_active' => true]);
        $u->syncRoles([$role]);

        return $u;
    }

    private function doc(): array
    {
        return AgreementContract::build([
            'school' => ['name' => 'Alpha'], 'plan' => 'pro', 'months' => 12, 'students' => 10, 'rate_cents' => 18000,
            'amount_cents' => 2160000, 'currency' => 'TZS', 'date' => '2026-12-21', 'reference' => null, 'signatory' => null,
        ], 'en');
    }

    public function test_only_the_superadmin_can_read_or_change_the_company_details(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->putJson(self::URL, ['tin' => '123-456-789'])->assertUnauthorized();
        foreach (['admin', 'accountant'] as $role) {
            $u = $this->user($role);
            $this->actingAs($u)->getJson(self::URL)->assertForbidden();
            $this->actingAs($u)->putJson(self::URL, ['tin' => '123-456-789'])->assertForbidden();
        }
        $this->assertSame(0, PlatformSetting::count());
    }

    public function test_it_falls_back_to_the_env_defaults_until_something_is_saved(): void
    {
        $admin = $this->user('superadmin');
        $this->actingAs($admin)->getJson(self::URL)->assertOk()
            ->assertJsonPath('effective.address', 'Tanzania')->assertJsonPath('effective.payment_due_days', 7)
            ->assertJsonPath('data.tin', '');
    }

    public function test_values_are_validated(): void
    {
        $admin = $this->user('superadmin');
        $bad = [
            ['phone' => 'call me'], ['phone' => '12'], ['phone' => '+255 7<script>'], ['email' => 'not-an-email'],
            ['tin' => 'a b c d'], ['tin' => '12'], ['payment_due_days' => 0], ['payment_due_days' => 61], ['payment_due_days' => 'seven'],
            ['company_name' => str_repeat('x', 121)], ['address' => str_repeat('x', 256)],
        ];
        foreach ($bad as $payload) {
            $this->actingAs($admin)->putJson(self::URL, $payload)->assertStatus(422);
        }
        $this->assertSame(0, PlatformSetting::count());
    }

    public function test_saved_details_show_up_on_new_agreements_but_not_on_ones_already_built(): void
    {
        $admin = $this->user('superadmin');
        $before = $this->doc();
        $this->assertArrayNotHasKey('tin', $before['parties']['provider']);

        $this->actingAs($admin)->putJson(self::URL, [
            'company_name' => 'nexoryaTECH Ltd', 'address' => 'Plot 1, Samora Ave, Dar es Salaam, Tanzania', 'phone' => '+255 712 345 678',
            'email' => 'info@nexoryatech.com', 'tin' => '123-456-789', 'payment_due_days' => 14,
        ])->assertOk()->assertJsonPath('effective.tin', '123-456-789')->assertJsonPath('data.payment_due_days', '14');

        $after = $this->doc();
        $this->assertSame('nexoryaTECH Ltd', $after['parties']['provider']['name']);
        $this->assertSame('123-456-789', $after['parties']['provider']['tin']);
        $this->assertSame('+255 712 345 678', $after['parties']['provider']['phone']);
        $this->assertSame('Plot 1, Samora Ave, Dar es Salaam, Tanzania', $after['parties']['provider']['address']);
        $this->assertStringContainsString('14', json_encode($after['parts']));
        $this->assertSame(14, PlatformProfile::paymentDueDays());

        // A document built before the change keeps what it said (signed agreements store their own copy).
        $this->assertArrayNotHasKey('tin', $before['parties']['provider']);
    }

    public function test_clearing_a_field_goes_back_to_the_default_and_values_are_trimmed(): void
    {
        $admin = $this->user('superadmin');
        $this->actingAs($admin)->putJson(self::URL, ['address' => '  Plot 9  ', 'tin' => '111-222-333'])->assertOk();
        $this->assertSame('Plot 9', PlatformSetting::where('key', 'address')->value('value'));

        $this->actingAs($admin)->putJson(self::URL, ['address' => '', 'tin' => null])->assertOk()
            ->assertJsonPath('effective.address', 'Tanzania')->assertJsonPath('effective.tin', '');
        $this->assertSame(0, PlatformSetting::count());
    }

    public function test_unknown_fields_are_ignored(): void
    {
        $admin = $this->user('superadmin');
        $this->actingAs($admin)->putJson(self::URL, ['tin' => '123-456-789', 'product' => 'Evil', 'app_key' => 'x', 'key' => 'is_admin'])->assertOk();
        $this->assertSame(['tin'], PlatformSetting::pluck('key')->all());
        $this->assertSame('ShulePay', PlatformProfile::provider()['product']);
    }

    public function test_the_company_contact_is_public_and_shows_only_name_phone_and_email(): void
    {
        config(['agreements.provider.phone' => '', 'agreements.provider.tin' => '123-456-789']);
        PlatformSetting::updateOrCreate(['key' => 'phone'], ['value' => '+255 743 519 104']);

        $r = $this->getJson('/api/platform/contact')->assertOk();

        $this->assertSame('+255 743 519 104', $r->json('phone'));
        $this->assertSame(['name', 'phone', 'email'], array_keys($r->json()));
        $this->assertStringNotContainsString('123-456-789', $r->getContent());
    }
}
