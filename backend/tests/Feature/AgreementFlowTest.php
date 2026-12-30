<?php

namespace Tests\Feature;

use App\Actions\ProvisionSchool;
use App\Models\School;
use App\Models\ServiceAgreement;
use App\Models\Subscription;
use App\Models\SubscriptionPricingTier;
use App\Models\User;
use App\Services\TenancyManager;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The school owner's side of the service agreement, in a real school database: the trial has
 * ended, the school picks a package, reads the agreement and signs it with their password.
 */
class AgreementFlowTest extends TestCase
{
    /** @var array<int, School> */
    private array $schools = [];

    private array $tiersBefore = [];

    private array $emails = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tiersBefore = SubscriptionPricingTier::pluck('is_active', 'id')->all();
        SubscriptionPricingTier::query()->update(['is_active' => false]);
        $this->tier('basic', 30000);
        $this->tier('pro', 50000);
        // no enterprise price on purpose
    }

    protected function tearDown(): void
    {
        $tenancy = app(TenancyManager::class);
        if ($tenancy->isInitialized()) {
            $tenancy->end();
        }

        foreach ($this->schools as $school) {
            $school = $school->fresh();
            if ($school?->database) {
                try {
                    DB::connection('mysql')->statement("DROP DATABASE IF EXISTS `{$school->database}`");
                } catch (\Throwable) {
                }
            }
            ServiceAgreement::where('school_id', $school?->id)->delete();
            Subscription::where('school_id', $school?->id)->delete();
            User::where('school_id', $school?->id)->forceDelete();
            $school?->forceDelete();
        }
        User::whereIn('email', $this->emails)->forceDelete();
        SubscriptionPricingTier::whereNotIn('id', array_keys($this->tiersBefore))->delete();
        foreach ($this->tiersBefore as $id => $active) {
            SubscriptionPricingTier::whereKey($id)->update(['is_active' => $active]);
        }

        parent::tearDown();
    }

    private function tier(string $plan, int $cents): void
    {
        SubscriptionPricingTier::create(['plan' => $plan, 'price_per_student_cents' => $cents, 'currency' => 'TZS', 'min_students' => 1, 'label' => ucfirst($plan), 'is_active' => true]);
    }

    private function school(): School
    {
        foreach (['superadmin', 'admin', 'accountant'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        $slug = 'test-agr-'.substr(md5(uniqid()), 0, 6);
        $school = School::create(['name' => 'Agreement Test School', 'code' => 'AG'.rand(10, 99), 'slug' => $slug, 'level' => 'primary', 'email' => "admin.{$slug}@test.local", 'registration_number' => 'REG/123']);
        app(ProvisionSchool::class)->execute($school, trialDays: 30, trialPlan: 'enterprise');
        // The trial has ended.
        Subscription::where('school_id', $school->id)->update(['status' => 'trial', 'plan' => 'basic', 'trial_ends_at' => now()->subDay(), 'starts_at' => now()->subDays(31)]);

        return $this->schools[] = $school;
    }

    private function user(string $role, ?School $school, array $extra = []): User
    {
        $u = User::create($extra + [
            'name' => ucfirst($role).' Person', 'email' => $role.'.'.uniqid().'@agreement-test.local', 'password' => Hash::make('Correct-horse-9'),
            'school_id' => $school?->id, 'is_active' => true,
        ]);
        $u->syncRoles([$role]);
        $this->emails[] = $u->email;
        if ($school) {
            $this->inTenant($school, fn () => DB::table('users')->insert([
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'password' => $u->password, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]));
        }

        return $u;
    }

    private function inTenant(School $school, callable $fn): mixed
    {
        $tenancy = app(TenancyManager::class);
        if ($tenancy->isInitialized()) {
            $tenancy->end();
        }
        $tenancy->initialize($school->fresh());
        try {
            return $fn();
        } finally {
            $tenancy->end();
        }
    }

    private function enrol(School $school, int $count): void
    {
        $this->inTenant($school, function () use ($count) {
            for ($i = 1; $i <= $count; $i++) {
                DB::table('students')->insert(['first_name' => "Pupil{$i}", 'last_name' => 'Test', 'created_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    private function as(User $user, School $school): static
    {
        return $this->actingAs($user)->withHeaders(['X-School-Slug' => $school->slug]);
    }

    public function test_after_the_trial_the_owner_picks_a_package_signs_and_the_platform_is_told(): void
    {
        Http::fake(['*' => Http::response(['success' => true], 200)]);
        config(['sms.enabled' => true, 'sms.kilakona.api_key' => 'k', 'sms.kilakona.secret_key' => 's', 'sms.kilakona.sender_id' => 'ShulePay']);
        $school = $this->school();
        $owner = $this->user('admin', $school);
        $this->user('superadmin', null, ['phone' => '0712000111']);
        $this->enrol($school, 25);

        // The trial wall is up for the rest of the app, but not for the agreement.
        $this->as($owner, $school)->getJson('/api/students')->assertStatus(402)->assertJsonPath('code', 'TRIAL_EXPIRED');

        $options = $this->as($owner, $school)->getJson('/api/agreement/options?months=3')->assertOk()
            ->assertJsonPath('student_count', 25)->assertJsonPath('months', 3)->assertJsonPath('current', null);
        $plans = collect($options->json('plans'))->keyBy('plan');
        $this->assertSame(25 * 30000 * 3, $plans['basic']['amount_cents']);
        $this->assertSame(25 * 50000 * 3, $plans['pro']['amount_cents']);
        $this->assertFalse($plans['enterprise']['available']);

        $preview = $this->as($owner, $school)->getJson('/api/agreement/preview?plan=pro&months=3')->assertOk();
        $this->assertSame('TZS 37,500', $preview->json('document.summary.4.value'));
        $this->assertSame($owner->name, $preview->json('document.signatory.name'));
        $this->assertSame('Agreement Test School', $preview->json('document.parties.client.name'));

        $sign = $this->as($owner, $school)->postJson('/api/agreement/sign', [
            'plan' => 'pro', 'months' => 3, 'amount_cents' => 1, // a made-up price from the client is ignored
            'password' => 'Correct-horse-9', 'password_confirmation' => 'Correct-horse-9', 'accept_terms' => true, 'accept_privacy' => true,
        ])->assertCreated()->assertJsonPath('current.status', 'submitted')->assertJsonPath('current.amount_cents', 25 * 50000 * 3);

        $a = ServiceAgreement::where('school_id', $school->id)->firstOrFail();
        $this->assertMatchesRegularExpression('/^NXT-\d{4}-\d{5}$/', $a->reference);
        $this->assertSame($sign->json('current.reference'), $a->reference);
        $this->assertSame($owner->id, (int) $a->signed_by);
        $this->assertNotEmpty($a->signer_ip);
        $this->assertSame(['content' => true, 'signature' => true], $a->integrity());
        $this->assertSame($a->reference, $a->contentDocument()['reference']);
        $this->assertSame($owner->email, $a->contentDocument()['signatory']['email']);
        $this->assertStringNotContainsString('Correct-horse-9', $a->content.$a->signature_hash);

        // The superadmin gets one short SMS.
        Http::assertSent(fn ($r) => str_contains((string) ($r->data()['contacts'] ?? ''), '255712000111') && str_contains((string) ($r->data()['message'] ?? ''), $a->reference) && mb_strlen($r->data()['message']) <= 160);

        // A second signature while the first waits is refused, and the wall page can read the state.
        $this->as($owner, $school)->postJson('/api/agreement/sign', [
            'plan' => 'basic', 'months' => 1, 'password' => 'Correct-horse-9', 'password_confirmation' => 'Correct-horse-9', 'accept_terms' => true, 'accept_privacy' => true,
        ])->assertStatus(409);
        $this->assertSame(1, ServiceAgreement::where('school_id', $school->id)->count());
        $this->as($owner, $school)->getJson('/api/agreement/current')->assertOk()->assertJsonPath('current.reference', $a->reference);
    }

    public function test_the_password_is_the_signature_and_only_the_owner_may_sign(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $school = $this->school();
        $owner = $this->user('admin', $school);
        $accountant = $this->user('accountant', $school);
        $good = ['plan' => 'basic', 'months' => 1, 'password' => 'Correct-horse-9', 'password_confirmation' => 'Correct-horse-9', 'accept_terms' => true, 'accept_privacy' => true];
        $sign = fn (array $override = [], ?User $as = null) => $this->as($as ?? $owner, $school)->postJson('/api/agreement/sign', $override + $good);

        // Other staff cannot reach any of it.
        foreach (['options', 'current', 'preview?plan=basic&months=1'] as $path) {
            $this->as($accountant, $school)->getJson("/api/agreement/{$path}")->assertForbidden();
        }
        $sign([], $accountant)->assertForbidden();

        // No students yet, so there is nothing to price.
        $sign()->assertStatus(422);
        $this->enrol($school, 10);

        $sign(['password' => 'wrong-password', 'password_confirmation' => 'wrong-password'])->assertStatus(422)->assertJsonValidationErrors('password');
        $sign(['password_confirmation' => 'Correct-horse-9-typo'])->assertStatus(422)->assertJsonValidationErrors('password_confirmation');
        $sign(['accept_terms' => false])->assertStatus(422)->assertJsonValidationErrors('accept_terms');
        $sign(['accept_privacy' => false])->assertStatus(422)->assertJsonValidationErrors('accept_privacy');
        $sign(['plan' => 'enterprise'])->assertStatus(422); // no price set for it
        $sign(['plan' => 'gold'])->assertStatus(422);
        $sign(['months' => 5])->assertStatus(422);
        $this->assertSame(0, ServiceAgreement::where('school_id', $school->id)->count());

        $sign()->assertCreated();
        $this->assertSame(1, ServiceAgreement::where('school_id', $school->id)->count());
    }

    public function test_guessing_the_password_is_rate_limited(): void
    {
        $school = $this->school();
        $owner = $this->user('admin', $school);
        $this->enrol($school, 5);
        $body = ['plan' => 'basic', 'months' => 1, 'password' => 'guess', 'password_confirmation' => 'guess', 'accept_terms' => true, 'accept_privacy' => true];

        $codes = [];
        for ($i = 0; $i < 7; $i++) {
            $codes[] = $this->as($owner, $school)->postJson('/api/agreement/sign', $body)->getStatusCode();
        }
        $this->assertSame([422, 422, 422, 422, 422, 429, 429], $codes);
        $this->assertSame(0, ServiceAgreement::where('school_id', $school->id)->count());
    }

    public function test_the_owner_can_print_only_after_the_platform_has_signed_too(): void
    {
        Http::fake(['*' => Http::response(['success' => true], 200)]);
        $school = $this->school();
        $owner = $this->user('admin', $school);
        $accountant = $this->user('accountant', $school);
        $super = $this->user('superadmin', null);
        $this->enrol($school, 8);
        $print = fn () => $this->as($owner, $school)->getJson('/api/agreement/signed-document');

        // Nothing signed yet.
        $print()->assertStatus(409)->assertJsonPath('code', 'NOT_COUNTERSIGNED');

        $this->as($owner, $school)->postJson('/api/agreement/sign', [
            'plan' => 'basic', 'months' => 1, 'password' => 'Correct-horse-9', 'password_confirmation' => 'Correct-horse-9', 'accept_terms' => true, 'accept_privacy' => true,
        ])->assertCreated()->assertJsonPath('current.can_print', false)->assertJsonPath('current.countersigned_at', null);
        $a = ServiceAgreement::where('school_id', $school->id)->firstOrFail();

        // Signed by the school only: still locked, on the status and on the document.
        $print()->assertStatus(409)->assertJsonPath('code', 'NOT_COUNTERSIGNED');
        $this->as($owner, $school)->getJson('/api/agreement/current')->assertJsonPath('current.can_print', false);

        // "Accepted" without the platform's signature is not enough either.
        $a->forceFill(['status' => 'accepted'])->save();
        $print()->assertStatus(409);
        $this->as($owner, $school)->getJson('/api/agreement/current')->assertJsonPath('current.can_print', false);
        $a->forceFill(['status' => 'submitted'])->save();

        // A rejection never unlocks it.
        $this->actingAs($super)->postJson("/api/superadmin/agreements/{$a->id}/reject", ['note' => 'Please fix'])->assertOk();
        $print()->assertStatus(409);
        ServiceAgreement::whereKey($a->id)->update(['status' => 'submitted', 'review_note' => null, 'reviewed_at' => null, 'reviewed_by' => null]);
        $a->refresh();

        // Another school's countersigned agreement does not unlock this one.
        $other = School::create(['name' => 'Other', 'code' => 'OT1', 'slug' => 'other-'.uniqid(), 'level' => 'primary', 'email' => 'o.'.uniqid().'@test.local']);
        $this->schools[] = $other;
        ServiceAgreement::create([
            'reference' => 'NXT-9999-00001', 'school_id' => $other->id, 'status' => 'accepted', 'plan' => 'basic', 'months' => 1, 'student_count' => 1,
            'price_per_student_cents' => 1, 'amount_cents' => 1, 'currency' => 'TZS', 'contract_version' => 'x', 'locale' => 'sw', 'content' => '{}',
            'content_hash' => 'x', 'signature_hash' => 'x', 'signed_by' => $super->id, 'signer_name' => 'x', 'signer_email' => 'x', 'signed_at' => now(),
            'countersigned_at' => now(), 'countersign_hash' => 'x', 'countersigned_by' => $super->id,
        ]);
        $print()->assertStatus(409);

        // The platform signs (password required): now the school can print.
        $this->actingAs($super)->postJson("/api/superadmin/agreements/{$a->id}/accept", ['password' => 'Correct-horse-9'])->assertOk();
        $a->refresh();
        $this->as($owner, $school)->getJson('/api/agreement/current')
            ->assertJsonPath('current.status', 'accepted')->assertJsonPath('current.can_print', true);

        $doc = $print()->assertOk()
            ->assertJsonPath('verified', true)->assertJsonPath('reference', $a->reference)
            ->assertJsonPath('signatures.client.name', $owner->name)->assertJsonPath('signatures.provider.name', $super->name)
            ->assertJsonPath('document.reference', $a->reference);
        $this->assertSame(16, strlen($doc->json('signatures.client.fingerprint')));
        $this->assertSame(16, strlen($doc->json('signatures.provider.fingerprint')));
        $this->assertStringNotContainsString($a->fresh()->signature_hash, $doc->getContent()); // only a short fingerprint leaves the server

        // It stays available once the service is active, but not to other staff.
        $a->forceFill(['status' => 'active'])->save();
        $print()->assertOk();
        $this->as($accountant, $school)->getJson('/api/agreement/signed-document')->assertForbidden();

        // A document that no longer matches its signatures is flagged, not hidden.
        $a->forceFill(['content_hash' => hash('sha256', 'other')])->save();
        $print()->assertOk()->assertJsonPath('verified', false);
    }
}
