<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SchoolSmsSetting;
use App\Models\User;
use App\Services\Sms\SmsBalance;
use App\Services\Sms\SmsGatewayInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Messages sent and messages left, per school: counted locally and asked of the provider.
 */
class SmsBalanceTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'sekret-balance-555';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'sms.enabled' => true, 'sms.driver' => 'kilakona', 'sms.low_balance' => 100,
            'sms.kilakona.api_key' => 'platform-key', 'sms.kilakona.secret_key' => 'platform-secret',
            'sms.kilakona.sender_id' => 'ShulePay',
        ]);
        foreach (['superadmin', 'owner', 'accountant', 'teacher'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    private function school(): School
    {
        $slug = 'bal-'.substr(md5(uniqid()), 0, 8);

        return School::create(['name' => 'Balance '.$slug, 'code' => 'B'.rand(100, 999), 'slug' => $slug, 'level' => 'primary', 'email' => "a.{$slug}@test.local"]);
    }

    private function user(string $role, ?School $school = null): User
    {
        $u = User::create([
            'name' => ucfirst($role), 'email' => $role.'.'.uniqid().'@bal-test.local', 'password' => Hash::make('password'),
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

    private function sendAs(School $school): bool
    {
        app()->instance('active_school', $school);

        return app(SmsGatewayInterface::class)->send('+255712345678', 'hello');
    }

    public function test_every_message_that_leaves_is_counted_for_its_school(): void
    {
        Http::fake(['*' => Http::response(['success' => true, 'code' => 200])]);
        $a = $this->school();
        $b = $this->school();
        $this->own($a);
        SchoolSmsSetting::create(['school_id' => $b->id, 'mode' => 'platform']);

        $this->sendAs($a);
        $this->sendAs($a);
        $this->sendAs($b);

        $this->assertSame(2, SchoolSmsSetting::where('school_id', $a->id)->value('sent_count'));
        $this->assertSame(1, SchoolSmsSetting::where('school_id', $b->id)->value('sent_count'));
    }

    public function test_failed_blocked_and_switched_off_messages_are_not_counted(): void
    {
        $a = $this->school();
        $this->own($a);
        Http::fake(['*' => Http::response(['success' => false, 'code' => 500], 500)]);
        $this->assertFalse($this->sendAs($a));

        $off = $this->school();
        SchoolSmsSetting::create(['school_id' => $off->id, 'mode' => 'disabled']);
        $this->assertFalse($this->sendAs($off));

        // SMS globally off: the gateways only log, nothing really leaves.
        config(['sms.enabled' => false]);
        Http::fake(['*' => Http::response(['success' => true, 'code' => 200])]);
        $this->sendAs($a);

        $this->assertSame(0, SchoolSmsSetting::where('school_id', $a->id)->value('sent_count'));
        $this->assertSame(0, SchoolSmsSetting::where('school_id', $off->id)->value('sent_count'));
    }

    public function test_the_provider_balance_is_read_with_the_schools_own_keys_and_cached(): void
    {
        Http::fake(['*kilakona*' => Http::response(['code' => 200, 'data' => ['totalSms' => 1980], 'success' => true, 'message' => 'Balance'])]);
        $a = $this->school();
        $this->own($a);

        $first = SmsBalance::forSchool($a);
        $this->assertSame(1980, $first['remaining']);
        SmsBalance::forSchool($a);

        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->hasHeader('api_key', 'school-key-1234') && $r->hasHeader('api_secret', self::SECRET) && str_contains($r->url(), '/message/balance'));
        $this->assertStringNotContainsString(self::SECRET, json_encode(Cache::get('sms-balance:school:'.$a->id.':'.SchoolSmsSetting::where('school_id', $a->id)->first()->updated_at->timestamp)));
    }

    public function test_a_provider_failure_is_reported_not_guessed(): void
    {
        Http::fake(['*' => Http::response(['code' => 401, 'success' => false, 'message' => 'bad keys'], 401)]);
        $a = $this->school();
        $this->own($a);

        $r = SmsBalance::forSchool($a);

        $this->assertNull($r['remaining']);
        $this->assertNotEmpty($r['error']);
        $this->assertStringNotContainsString(self::SECRET, json_encode($r));
        $this->assertFalse(SmsBalance::isLow(null));
        $this->assertTrue(SmsBalance::isLow(100));
        $this->assertFalse(SmsBalance::isLow(101));
    }

    public function test_the_superadmin_sees_sent_and_remaining_for_every_school(): void
    {
        Http::fake(['*kilakona*' => Http::response(['code' => 200, 'data' => ['totalSms' => 40], 'success' => true])]);
        $a = $this->school();
        $this->own($a);
        SchoolSmsSetting::where('school_id', $a->id)->update(['sent_count' => 460]);
        $b = $this->school();
        SchoolSmsSetting::create(['school_id' => $b->id, 'mode' => 'platform']);
        SchoolSmsSetting::where('school_id', $b->id)->update(['sent_count' => 7]);

        $super = $this->user('superadmin');

        $list = $this->actingAs($super)->getJson('/api/superadmin/sms-service')->assertOk()->json('data');
        $byId = collect($list)->keyBy('school_id');
        $this->assertSame(460, $byId[$a->id]['sent_count']);
        $this->assertSame(7, $byId[$b->id]['sent_count']);

        $bal = $this->actingAs($super)->getJson('/api/superadmin/sms-service/balances')->assertOk()->json();
        $this->assertSame(40, $bal['data'][$a->id]['remaining']);
        $this->assertTrue($bal['data'][$a->id]['low']);
        $this->assertArrayNotHasKey($b->id, $bal['data']);
        $this->assertStringNotContainsString(self::SECRET, json_encode($bal));
        $this->assertStringNotContainsString('school-key-1234', json_encode($bal));
    }

    public function test_only_the_superadmin_may_read_all_balances(): void
    {
        $a = $this->school();

        $this->getJson('/api/superadmin/sms-service/balances')->assertUnauthorized();
        $this->actingAs($this->user('owner', $a))->getJson('/api/superadmin/sms-service/balances')->assertForbidden();
        $this->actingAs($this->user('accountant', $a))->getJson('/api/superadmin/sms-service/balances')->assertForbidden();
    }

    public function test_a_school_may_read_only_its_own_balance_and_only_finance_staff(): void
    {
        $this->getJson('/api/sms/balance')->assertUnauthorized();
        $a = $this->school();
        $this->own($a);

        $this->actingAs($this->user('teacher', $a))->getJson('/api/sms/balance')->assertForbidden();
    }
}
