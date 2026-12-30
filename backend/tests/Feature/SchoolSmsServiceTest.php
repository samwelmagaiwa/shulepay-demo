<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\School;
use App\Models\SchoolSmsSetting;
use App\Models\User;
use App\Services\Sms\SmsGatewayInterface;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Each school's own SMS account, managed by the superadmin. Central database only.
 */
class SchoolSmsServiceTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'sekret-zzz-987654';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'sms.enabled' => true, 'sms.driver' => 'kilakona',
            'sms.kilakona.api_key' => 'platform-key', 'sms.kilakona.secret_key' => 'platform-secret',
            'sms.kilakona.sender_id' => 'ShulePay',
        ]);
        foreach (['superadmin', 'owner', 'accountant'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    private function school(string $name): School
    {
        $slug = 'sms-'.substr(md5(uniqid()), 0, 8);

        return School::create(['name' => $name, 'code' => 'S'.rand(100, 999), 'slug' => $slug, 'level' => 'primary', 'email' => "a.{$slug}@test.local"]);
    }

    private function user(string $role, ?School $school = null): User
    {
        $u = User::create([
            'name' => ucfirst($role), 'email' => $role.'.'.uniqid().'@sms-test.local', 'password' => Hash::make('password'),
            'school_id' => $school?->id, 'is_active' => true,
        ]);
        $u->syncRoles([$role]);

        return $u;
    }

    private function own(School $school, array $extra = []): SchoolSmsSetting
    {
        return SchoolSmsSetting::create(array_merge([
            'school_id' => $school->id, 'mode' => 'custom', 'provider' => 'kilakona', 'sender_id' => 'MAGRETH SCH',
            'api_key' => 'school-key-1234', 'secret_key' => self::SECRET, 'verified_at' => now(),
        ], $extra));
    }

    private function sendAs(?School $school): bool
    {
        $school ? app()->instance('active_school', $school) : app()->forgetInstance('active_school');

        return app(SmsGatewayInterface::class)->send('+255712345678', 'hello');
    }

    public function test_only_the_superadmin_can_manage_school_sms(): void
    {
        $school = $this->school('Alpha');

        $this->getJson('/api/superadmin/sms-service')->assertUnauthorized();
        foreach (['owner', 'accountant'] as $role) {
            $u = $this->user($role, $school);
            $this->actingAs($u)->getJson('/api/superadmin/sms-service')->assertForbidden();
            $this->actingAs($u)->putJson("/api/superadmin/schools/{$school->id}/sms-service", ['mode' => 'disabled'])->assertForbidden();
            $this->actingAs($u)->postJson("/api/superadmin/schools/{$school->id}/sms-service/test", ['phone' => '0712345678'])->assertForbidden();
        }

        $this->actingAs($this->user('superadmin'))->getJson('/api/superadmin/sms-service')
            ->assertOk()->assertJsonPath('platform.sender_id', 'ShulePay')->assertJsonFragment(['name' => 'Alpha', 'mode' => 'disabled']);
    }

    public function test_keys_are_encrypted_never_returned_and_never_audited(): void
    {
        $school = $this->school('Alpha');
        $admin = $this->user('superadmin');

        $res = $this->actingAs($admin)->putJson("/api/superadmin/schools/{$school->id}/sms-service", [
            'mode' => 'disabled', 'provider' => 'kilakona', 'sender_id' => 'ALPHA SCH', 'api_key' => 'school-key-1234', 'secret_key' => self::SECRET,
        ])->assertOk()->assertJsonPath('data.has_keys', true)->assertJsonPath('data.api_key_hint', '••••1234');

        $this->assertStringNotContainsString(self::SECRET, $res->getContent());
        $this->assertStringNotContainsString('school-key-1234', $res->getContent());
        $this->assertStringNotContainsString(self::SECRET, $this->actingAs($admin)->getJson('/api/superadmin/sms-service')->getContent());

        $raw = DB::table('school_sms_settings')->where('school_id', $school->id)->first();
        $this->assertNotSame(self::SECRET, $raw->secret_key);
        $this->assertNotSame('school-key-1234', $raw->api_key);
        $this->assertSame(self::SECRET, SchoolSmsSetting::where('school_id', $school->id)->first()->secret_key);

        $audit = AuditLog::where('action', 'sms_service.updated')->get();
        $this->assertCount(1, $audit);
        $this->assertStringNotContainsString(self::SECRET, json_encode($audit->toArray()));
        $this->assertStringNotContainsString('school-key-1234', json_encode($audit->toArray()));
    }

    public function test_own_account_needs_a_successful_test_first_and_changes_void_it(): void
    {
        $school = $this->school('Alpha');
        $admin = $this->user('superadmin');
        $url = "/api/superadmin/schools/{$school->id}/sms-service";

        $this->actingAs($admin)->putJson($url, ['mode' => 'custom'])->assertStatus(422);
        $this->actingAs($admin)->putJson($url, ['mode' => 'platform', 'provider' => 'kilakona', 'sender_id' => 'BAD!', 'api_key' => 'k', 'secret_key' => 's'])
            ->assertStatus(422)->assertJsonValidationErrors('sender_id');

        $this->actingAs($admin)->putJson($url, ['mode' => 'platform', 'provider' => 'kilakona', 'sender_id' => 'ALPHA SCH', 'api_key' => 'school-key-1234', 'secret_key' => self::SECRET])->assertOk();
        $this->actingAs($admin)->putJson($url, ['mode' => 'custom'])->assertStatus(422); // saved but never tested

        $reply = ['success' => false, 'message' => 'bad credentials'];
        Http::fake(function () use (&$reply) {
            return Http::response($reply, 200);
        });
        $this->actingAs($admin)->postJson("{$url}/test", ['phone' => '0712345678'])->assertStatus(422)->assertJsonPath('ok', false);
        $this->assertNull(SchoolSmsSetting::first()->verified_at);

        $reply = ['success' => true];
        $this->actingAs($admin)->postJson("{$url}/test", ['phone' => '0712345678'])->assertOk()->assertJsonPath('ok', true);
        $this->assertNotNull(SchoolSmsSetting::first()->verified_at);
        $this->actingAs($admin)->putJson($url, ['mode' => 'custom'])->assertOk()->assertJsonPath('data.mode', 'custom');

        // New keys void the proof, so the account has to be tested again before it stays in use.
        $this->actingAs($admin)->putJson($url, ['mode' => 'custom', 'api_key' => 'another-key-0000'])
            ->assertOk()->assertJsonPath('reverted_to_platform', true)->assertJsonPath('data.mode', 'platform');
        $this->assertNull(SchoolSmsSetting::first()->verified_at);
        $this->assertSame('another-key-0000', SchoolSmsSetting::first()->api_key);
        // Leaving the key fields blank keeps the ones on file.
        $this->actingAs($admin)->putJson($url, ['mode' => 'platform', 'api_key' => ''])->assertOk()->assertJsonPath('data.has_keys', true);
    }

    public function test_each_school_sends_from_its_own_sender_and_shared_schools_use_the_platform(): void
    {
        Http::fake(['*' => Http::response(['success' => true], 200)]);
        $alpha = $this->school('Alpha');
        $beta = $this->school('Beta');
        $this->own($alpha);
        SchoolSmsSetting::create(['school_id' => $beta->id, 'mode' => 'platform']);

        $this->assertTrue($this->sendAs($alpha));
        $this->assertTrue($this->sendAs($beta));
        $this->assertTrue($this->sendAs(null));

        $sent = Http::recorded();
        $this->assertCount(3, $sent);
        $this->assertSame(['school-key-1234', self::SECRET, 'MAGRETH SCH'], [$sent[0][0]->header('api-key')[0], $sent[0][0]->header('api_secret')[0], $sent[0][0]['senderId']]);
        foreach ([1, 2] as $i) {
            $this->assertSame(['platform-key', 'platform-secret', 'ShulePay'], [$sent[$i][0]->header('api-key')[0], $sent[$i][0]->header('api_secret')[0], $sent[$i][0]['senderId']]);
        }
    }

    public function test_a_new_school_sends_nothing_until_the_superadmin_switches_sms_on(): void
    {
        Http::fake(['*' => Http::response(['success' => true], 200)]);
        $fresh = $this->school('Fresh');
        $admin = $this->user('superadmin');

        $this->assertFalse($this->sendAs($fresh));
        Http::assertNothingSent();
        $this->actingAs($admin)->getJson('/api/superadmin/sms-service')->assertJsonFragment(['name' => 'Fresh', 'mode' => 'disabled']);

        $this->actingAs($admin)->putJson("/api/superadmin/schools/{$fresh->id}/sms-service", ['mode' => 'platform'])->assertOk();
        $this->assertTrue($this->sendAs($fresh));
        Http::assertSentCount(1);

        $this->actingAs($admin)->putJson("/api/superadmin/schools/{$fresh->id}/sms-service", ['mode' => 'disabled'])->assertOk();
        $this->assertFalse($this->sendAs($fresh));
        Http::assertSentCount(1);
    }

    public function test_existing_schools_keep_the_shared_account_through_the_backfill_migration(): void
    {
        $old = $this->school('Old');
        $migration = require database_path('migrations/2026_12_21_100000_backfill_school_sms_settings.php');
        $migration->up();
        $migration->up(); // safe to run twice

        $this->assertSame('platform', SchoolSmsSetting::where('school_id', $old->id)->value('mode'));
        $this->assertSame(1, SchoolSmsSetting::where('school_id', $old->id)->count());
        Http::fake(['*' => Http::response(['success' => true], 200)]);
        $this->assertTrue($this->sendAs($old));
    }

    public function test_a_failing_own_account_never_falls_back_to_the_platform_account(): void
    {
        Http::fake(['*' => Http::response(['message' => 'down'], 500)]);
        $alpha = $this->school('Alpha');
        $this->own($alpha);

        $this->assertFalse($this->sendAs($alpha));
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->header('api-key')[0] === 'school-key-1234');
    }

    public function test_an_incomplete_own_account_and_a_disabled_school_send_nothing(): void
    {
        Http::fake();
        $incomplete = $this->school('Incomplete');
        $this->own($incomplete, ['api_key' => null, 'secret_key' => null]);
        $off = $this->school('Off');
        SchoolSmsSetting::create(['school_id' => $off->id, 'mode' => 'disabled']);

        $this->assertFalse($this->sendAs($incomplete));
        $this->assertFalse($this->sendAs($off));
        Http::assertNothingSent();
    }

    public function test_messages_from_shulepay_itself_always_use_the_platform_account(): void
    {
        Http::fake(['*' => Http::response(['success' => true], 200)]);
        $alpha = $this->school('Alpha');
        $this->own($alpha);
        app()->instance('active_school', $alpha);

        $this->assertTrue(app(SmsService::class)->platform()->send('0712345678', 'Your code is 123456'));

        Http::assertSent(fn ($r) => $r->header('api-key')[0] === 'platform-key' && $r['senderId'] === 'ShulePay');
    }

    public function test_the_platform_wide_switch_still_stops_everything(): void
    {
        Http::fake();
        config(['sms.enabled' => false]);
        $alpha = $this->school('Alpha');
        $this->own($alpha);
        $admin = $this->user('superadmin');

        $this->sendAs($alpha);
        Http::assertNothingSent();
        $this->actingAs($admin)->postJson("/api/superadmin/schools/{$alpha->id}/sms-service/test", ['phone' => '0712345678'])->assertStatus(422);
        Http::assertNothingSent();
    }
}
