<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\PrimaryFeeCategory;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Changing the defined fees needs the user's own password first (a short, single-use pass held
 * on the server), then an explicit confirmation, then the save.
 */
class PrimaryFeeUnlockTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['accountant', 'admin', 'parent', 'teacher'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->school = School::create(['name' => 'Msingi', 'code' => 'MSG', 'slug' => 'msingi', 'level' => 'primary']);
    }

    private function userWith(string $role): User
    {
        $user = User::factory()->create(['school_id' => $this->school->id, 'password' => Hash::make('secret-password')]);
        $user->assignRole($role);

        return $user;
    }

    /** Each request gets a fresh guard, the way production serves one request per process. */
    private function as(User $user): static
    {
        Auth::forgetGuards();
        app()->forgetInstance('active_school');

        return $this->withToken($user->createToken('t')->plainTextToken);
    }

    private function payload(int $hostel = 125000000, array $extra = []): array
    {
        return array_merge([
            'confirm' => true,
            'tiers' => ['std_4_6' => [['category' => 'hostel', 'amount_cents' => $hostel]]],
        ], $extra);
    }

    private function hostelCents(): ?int
    {
        return PrimaryFeeCategory::allSchools()->where('school_id', $this->school->id)
            ->where('class_tier', 'std_4_6')->where('category', 'hostel')->value('amount_cents');
    }

    private function unlock(User $user, string $password = 'secret-password')
    {
        return $this->as($user)->postJson('/api/primary-fee-categories/unlock', ['password' => $password]);
    }

    public function test_the_fees_can_be_read_without_unlocking(): void
    {
        $this->as($this->userWith('accountant'))->getJson('/api/primary-fee-categories')->assertOk()->assertJsonStructure(['tiers' => ['std_4_6', 'std_1_3']]);
    }

    public function test_saving_without_the_password_is_refused_and_changes_nothing(): void
    {
        $user = $this->userWith('accountant');

        $this->as($user)->putJson('/api/primary-fee-categories', $this->payload())
            ->assertForbidden()->assertJson(['code' => 'PASSWORD_REQUIRED']);

        $this->assertNull($this->hostelCents());
    }

    public function test_a_flag_sent_by_the_browser_cannot_stand_in_for_the_password(): void
    {
        $user = $this->userWith('accountant');

        $this->as($user)->putJson('/api/primary-fee-categories', $this->payload(125000000, ['unlocked' => true, 'password' => 'secret-password']))
            ->assertForbidden();

        $this->assertNull($this->hostelCents());
    }

    public function test_a_wrong_password_does_not_unlock(): void
    {
        $user = $this->userWith('accountant');

        $this->unlock($user, 'not-the-password')->assertStatus(422)->assertJsonValidationErrors('password');
        $this->as($user)->putJson('/api/primary-fee-categories', $this->payload())->assertForbidden();

        $this->assertNull($this->hostelCents());
    }

    public function test_the_right_password_then_confirmation_saves_and_is_audited(): void
    {
        $user = $this->userWith('accountant');

        $this->unlock($user)->assertOk()->assertJsonStructure(['unlocked_until']);
        $res = $this->as($user)->putJson('/api/primary-fee-categories', $this->payload(125000000))->assertOk();

        $this->assertSame(125000000, $this->hostelCents());
        $hostel = collect($res->json('tiers.std_4_6'))->firstWhere('category', 'hostel');
        $this->assertSame(125000000, $hostel['amount_cents']);

        $log = AuditLog::where('action', 'primary_fees.updated')->first();
        $this->assertNotNull($log);
        $this->assertSame($user->id, $log->user_id);
        $this->assertSame(125000000, $log->after['std_4_6.hostel']);
    }

    public function test_the_pass_is_spent_by_one_save(): void
    {
        $user = $this->userWith('accountant');

        $this->unlock($user)->assertOk();
        $this->as($user)->putJson('/api/primary-fee-categories', $this->payload(125000000))->assertOk();
        $this->as($user)->putJson('/api/primary-fee-categories', $this->payload(130000000))->assertForbidden()->assertJson(['code' => 'PASSWORD_REQUIRED']);

        $this->assertSame(125000000, $this->hostelCents());
    }

    public function test_saving_without_confirming_is_refused_and_keeps_the_pass(): void
    {
        $user = $this->userWith('accountant');

        $this->unlock($user)->assertOk();
        $this->as($user)->putJson('/api/primary-fee-categories', ['tiers' => $this->payload()['tiers']])
            ->assertStatus(422)->assertJsonValidationErrors('confirm');
        $this->assertNull($this->hostelCents());

        // A typo or a forgotten tick does not cost the user the pass.
        $this->as($user)->putJson('/api/primary-fee-categories', $this->payload())->assertOk();
    }

    public function test_an_absurd_amount_is_rejected_before_it_reaches_the_database(): void
    {
        $user = $this->userWith('accountant');

        $this->unlock($user)->assertOk();
        $this->as($user)->putJson('/api/primary-fee-categories', $this->payload(100000000001))
            ->assertStatus(422)->assertJsonValidationErrors('tiers.std_4_6.0.amount_cents');

        $this->assertNull($this->hostelCents());
    }

    public function test_one_users_pass_does_not_unlock_another_user(): void
    {
        $first = $this->userWith('accountant');
        $second = $this->userWith('accountant');

        $this->unlock($first)->assertOk();
        $this->as($second)->putJson('/api/primary-fee-categories', $this->payload())->assertForbidden();

        $this->assertNull($this->hostelCents());
    }

    public function test_guessing_the_password_is_rate_limited(): void
    {
        $user = $this->userWith('accountant');

        foreach (range(1, 6) as $_) {
            $this->unlock($user, 'wrong')->assertStatus(422);
        }
        $this->unlock($user, 'wrong')->assertStatus(429);
        // Even the right password is refused while the limit holds.
        $this->unlock($user)->assertStatus(429);
    }

    public function test_a_parent_cannot_unlock_or_save(): void
    {
        $parent = $this->userWith('parent');

        $this->unlock($parent)->assertForbidden();
        $this->as($parent)->putJson('/api/primary-fee-categories', $this->payload())->assertForbidden();

        $this->assertNull($this->hostelCents());
    }

    public function test_unauthenticated_requests_are_refused(): void
    {
        $this->postJson('/api/primary-fee-categories/unlock', ['password' => 'x'])->assertUnauthorized();
        $this->putJson('/api/primary-fee-categories', $this->payload())->assertUnauthorized();
    }
}
