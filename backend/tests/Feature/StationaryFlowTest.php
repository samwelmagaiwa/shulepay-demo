<?php

namespace Tests\Feature;

use App\Actions\ProvisionSchool;
use App\Models\InventoryItem;
use App\Models\School;
use App\Models\Subscription;
use App\Models\User;
use App\Services\TenancyManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Stationery end to end: the accountant registers an item in Inventory, a teacher
 * requests it, the accountant sees the request, approves it and issues the stock.
 *
 * Runs in a real school database and drops it afterwards.
 */
class StationaryFlowTest extends TestCase
{
    /** @var array<int, School> */
    private array $schools = [];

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
                    // best-effort
                }
            }
            Subscription::where('school_id', $school?->id)->delete();
            User::where('school_id', $school?->id)->forceDelete();
            $school?->forceDelete();
        }

        parent::tearDown();
    }

    private function school(): School
    {
        foreach (['accountant', 'teacher_pri', 'teacher_sec'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $slug = 'test-stat-'.substr(md5(uniqid()), 0, 6);
        $school = School::create(['name' => 'Stationery Test', 'code' => 'ST'.rand(10, 99), 'slug' => $slug, 'level' => 'primary', 'email' => "admin.{$slug}@test.local"]);
        app(ProvisionSchool::class)->execute($school, trialDays: 30, trialPlan: 'enterprise');
        Subscription::where('school_id', $school->id)->update(['status' => 'active', 'plan' => 'enterprise', 'starts_at' => now()->subDays(40), 'expires_at' => now()->addYear()]);

        return $this->schools[] = $school;
    }

    private function user(string $role, School $school, string $name): User
    {
        $u = User::create([
            'name' => $name, 'email' => $role.'.'.uniqid().'@stationary-test.local', 'password' => Hash::make('password'),
            'school_id' => $school->id, 'is_active' => true,
        ]);
        $u->syncRoles([$role]);

        // Staff also exist as rows in the school's own database, which is where the
        // requests' "who asked" and "who reviewed" are resolved.
        $this->inTenant($school, fn () => DB::table('users')->insert([
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'password' => $u->password,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]));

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

    private function as(User $user, School $school): static
    {
        return $this->actingAs($user)->withHeaders(['X-School-Slug' => $school->slug]);
    }

    private function stockOf(School $school, int $itemId): float
    {
        return $this->inTenant($school, fn () => (float) InventoryItem::findOrFail($itemId)->quantity);
    }

    public function test_teacher_requests_an_item_and_the_accountant_sees_approves_and_issues_it(): void
    {
        $school = $this->school();
        $accountant = $this->user('accountant', $school, 'Amina Accountant');
        $teacher = $this->user('teacher_pri', $school, 'Tumaini Teacher');
        $otherTeacher = $this->user('teacher_sec', $school, 'Other Teacher');

        $itemId = $this->as($accountant, $school)->postJson('/api/inventory/items', [
            'name' => 'Chalk', 'unit' => 'box', 'quantity' => 20, 'reorder_level' => 5,
        ])->assertCreated()->json('id');

        $this->as($teacher, $school)->getJson('/api/stationary/items')
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.name', 'Chalk');

        $requestId = $this->as($teacher, $school)->postJson('/api/stationary', [
            'item_id' => $itemId, 'quantity_requested' => 2, 'reason' => 'Class 3 lessons',
        ])->assertCreated()->assertJsonPath('status', 'pending')->json('id');

        $this->as($accountant, $school)->getJson('/api/stationary')
            ->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.id', $requestId)
            ->assertJsonPath('0.status', 'pending')
            ->assertJsonPath('0.user.name', 'Tumaini Teacher');

        $this->as($otherTeacher, $school)->getJson('/api/stationary')->assertOk()->assertJsonCount(0);

        $this->as($accountant, $school)->postJson("/api/stationary/{$requestId}/approve")
            ->assertOk()->assertJsonPath('status', 'approved')->assertJsonPath('reviewed_by', $accountant->id);
        $this->assertSame(20.0, $this->stockOf($school, $itemId), 'approving must not take stock out yet');

        $this->as($accountant, $school)->postJson("/api/stationary/{$requestId}/provide", ['quantity_provided' => 2])
            ->assertOk()->assertJsonPath('status', 'provided');
        $this->assertSame(18.0, $this->stockOf($school, $itemId));

        $this->as($teacher, $school)->getJson('/api/stationary')
            ->assertOk()->assertJsonPath('0.status', 'provided')->assertJsonPath('0.quantity_provided', '2.00');
    }

    public function test_a_teacher_cannot_register_items_or_review_requests(): void
    {
        $school = $this->school();
        $accountant = $this->user('accountant', $school, 'Amina Accountant');
        $teacher = $this->user('teacher_pri', $school, 'Tumaini Teacher');

        $this->as($teacher, $school)->postJson('/api/inventory/items', ['name' => 'Pens', 'unit' => 'box', 'quantity' => 5])
            ->assertForbidden();

        $itemId = $this->as($accountant, $school)->postJson('/api/inventory/items', ['name' => 'Pens', 'unit' => 'box', 'quantity' => 5])
            ->assertCreated()->json('id');
        $requestId = $this->as($teacher, $school)->postJson('/api/stationary', ['item_id' => $itemId, 'quantity_requested' => 1])
            ->assertCreated()->json('id');

        foreach (['approve', 'reject'] as $action) {
            $this->as($teacher, $school)->postJson("/api/stationary/{$requestId}/{$action}")->assertForbidden();
        }
        $this->as($teacher, $school)->postJson("/api/stationary/{$requestId}/provide", ['quantity_provided' => 1])->assertForbidden();
        $this->assertSame(5.0, $this->stockOf($school, $itemId));
    }

    public function test_items_with_no_stock_are_hidden_and_overdrawing_stock_is_refused(): void
    {
        $school = $this->school();
        $accountant = $this->user('accountant', $school, 'Amina Accountant');
        $teacher = $this->user('teacher_pri', $school, 'Tumaini Teacher');

        $emptyId = $this->as($accountant, $school)->postJson('/api/inventory/items', ['name' => 'Empty box', 'unit' => 'box', 'quantity' => 0])
            ->assertCreated()->json('id');
        $this->as($teacher, $school)->getJson('/api/stationary/items')->assertOk()->assertJsonCount(0);
        $this->as($teacher, $school)->postJson('/api/stationary', ['item_id' => $emptyId, 'quantity_requested' => 1])->assertStatus(422);

        $itemId = $this->as($accountant, $school)->postJson('/api/inventory/items', ['name' => 'Markers', 'unit' => 'pcs', 'quantity' => 1])
            ->assertCreated()->json('id');
        $requestId = $this->as($teacher, $school)->postJson('/api/stationary', ['item_id' => $itemId, 'quantity_requested' => 3])
            ->assertCreated()->json('id');

        $this->as($accountant, $school)->postJson("/api/stationary/{$requestId}/provide", ['quantity_provided' => 3])
            ->assertStatus(422);
        $this->assertSame(1.0, $this->stockOf($school, $itemId));
    }

    public function test_stationery_is_an_enterprise_feature_like_inventory(): void
    {
        $school = $this->school();
        $accountant = $this->user('accountant', $school, 'Amina Accountant');
        $teacher = $this->user('teacher_pri', $school, 'Tumaini Teacher');
        Subscription::where('school_id', $school->id)->update(['plan' => 'pro']);

        $this->as($teacher, $school)->getJson('/api/stationary/items')->assertForbidden();
        $this->as($teacher, $school)->postJson('/api/stationary', ['item_id' => 1, 'quantity_requested' => 1])->assertForbidden();
        $this->as($accountant, $school)->getJson('/api/stationary')->assertForbidden();
        $this->as($accountant, $school)->postJson('/api/inventory/items', ['name' => 'Pens', 'unit' => 'box', 'quantity' => 5])->assertForbidden();
    }

    public function test_inactive_items_and_fixed_assets_cannot_be_requested(): void
    {
        $school = $this->school();
        $accountant = $this->user('accountant', $school, 'Amina Accountant');
        $teacher = $this->user('teacher_pri', $school, 'Tumaini Teacher');

        $inactiveId = $this->as($accountant, $school)->postJson('/api/inventory/items', ['name' => 'Old stapler', 'unit' => 'pcs', 'quantity' => 4])
            ->assertCreated()->json('id');
        $assetId = $this->as($accountant, $school)->postJson('/api/inventory/items', ['name' => 'Desk', 'unit' => 'pcs', 'quantity' => 4])
            ->assertCreated()->json('id');

        $this->as($accountant, $school)->putJson("/api/inventory/items/{$inactiveId}", ['is_active' => false])->assertOk();
        $this->inTenant($school, fn () => InventoryItem::whereKey($assetId)->update(['type' => 'fixed_asset']));

        foreach ([$inactiveId, $assetId] as $id) {
            $this->as($teacher, $school)->postJson('/api/stationary', ['item_id' => $id, 'quantity_requested' => 1])->assertStatus(422);
        }
        $this->as($teacher, $school)->getJson('/api/stationary/items')->assertOk()->assertJsonCount(0);
    }
}
