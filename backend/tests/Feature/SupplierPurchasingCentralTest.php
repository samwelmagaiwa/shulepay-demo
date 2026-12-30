<?php

namespace Tests\Feature;

use App\Models\ExpenseCategory;
use App\Models\InventoryItem;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The supplier module in the shared (central) database, where every row carries a school_id.
 * The tenant test covers the full flow; this one covers what only central can get wrong:
 * schools staying apart from each other, per-school numbering, and amounts past 32 bits.
 */
class SupplierPurchasingCentralTest extends TestCase
{
    use RefreshDatabase;

    private School $a;

    private School $b;

    private User $ownerA;

    private User $accountantA;

    private User $ownerB;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => true]);

        foreach (['admin', 'accountant', 'owner', 'parent', 'superadmin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        $this->a = School::create(['name' => 'Msingi', 'code' => 'MSG', 'slug' => 'msingi', 'level' => 'primary']);
        $this->b = School::create(['name' => 'Baraka', 'code' => 'BRK', 'slug' => 'baraka', 'level' => 'primary']);

        $this->ownerA = User::factory()->create(['school_id' => $this->a->id]);
        $this->ownerA->assignRole('admin');
        $this->accountantA = User::factory()->create(['school_id' => $this->a->id]);
        $this->accountantA->assignRole('accountant');
        $this->ownerB = User::factory()->create(['school_id' => $this->b->id]);
        $this->ownerB->assignRole('admin');
    }

    private function as(User $user)
    {
        $this->app['auth']->forgetGuards();
        // A real request starts with no school bound; the test app would keep the previous request's.
        $this->app->forgetInstance('active_school');

        return $this->withToken($user->createToken('t')->plainTextToken);
    }

    public function test_schools_stay_apart_and_large_amounts_fit(): void
    {
        // The same e-mail at two schools used to be refused (a global unique index).
        $catA = $this->as($this->accountantA)->getJson('/api/suppliers/categories')->assertOk()->json('0.id');
        $catB = $this->as($this->ownerB)->getJson('/api/suppliers/categories')->assertOk()->json('0.id');
        $sa = $this->as($this->accountantA)->postJson('/api/suppliers', ['name' => 'Shared Name Ltd', 'email' => 'sales@shared.co.tz', 'vat_registered' => false, 'supplier_category_id' => $catA, 'phone' => '0712000111'])->assertCreated()->json();
        $sb = $this->as($this->ownerB)->postJson('/api/suppliers', ['name' => 'Shared Name Ltd', 'email' => 'sales@shared.co.tz', 'supplier_category_id' => $catB, 'phone' => '0712000222'])->assertCreated()->json();
        $this->assertSame('SUP-0001', $sa['code']);
        $this->assertSame('SUP-0001', $sb['code'], 'numbering is per school');
        $this->assertSame($this->a->id, $sa['school_id']);
        $this->assertSame($this->b->id, $sb['school_id']);

        $this->assertCount(1, $this->as($this->ownerA)->getJson('/api/suppliers')->assertOk()->json('data'));

        // TZS 50,000,000 = 5,000,000,000 cents — beyond a 32-bit column.
        $cat = ExpenseCategory::create(['school_id' => $this->a->id, 'name' => 'Construction', 'type' => 'capital']);
        $bill = $this->as($this->accountantA)->postJson('/api/supplier-bills', [
            'supplier_id' => $sa['id'], 'bill_number' => 'B-1', 'bill_date' => now()->toDateString(), 'expense_category_id' => $cat->id,
            'items' => [['description' => 'New classroom block', 'quantity' => 1, 'unit_price_cents' => 5000000000]],
        ])->assertCreated()->json();
        $this->assertSame(5000000000, $bill['total_cents']);

        // school B can neither see nor approve school A's bill
        $this->as($this->ownerB)->getJson("/api/supplier-bills/{$bill['id']}")->assertNotFound();
        $this->as($this->ownerB)->postJson("/api/supplier-bills/{$bill['id']}/approve")->assertNotFound();
        $this->assertCount(0, $this->as($this->ownerB)->getJson('/api/supplier-bills')->json('data'));

        $this->as($this->accountantA)->postJson("/api/supplier-bills/{$bill['id']}/approve")->assertForbidden();
        $this->as($this->ownerA)->postJson("/api/supplier-bills/{$bill['id']}/approve")->assertOk();
        $this->assertSame(5000000000, $this->as($this->ownerA)->getJson("/api/suppliers/{$sa['id']}")->json('balance_cents'));
        $this->assertDatabaseHas('expenses', ['supplier_bill_id' => $bill['id'], 'school_id' => $this->a->id, 'amount_cents' => 5000000000, 'payment_mode' => 'credit']);

        // a big payment from the accountant waits for the owner, then settles the bill
        $pay = $this->as($this->accountantA)->postJson('/api/supplier-payments', [
            'supplier_id' => $sa['id'], 'amount_cents' => 5000000000, 'method' => 'bank', 'payment_date' => now()->toDateString(),
        ])->assertCreated()->json();
        $this->assertSame('pending_approval', $pay['status']);
        $this->as($this->ownerB)->postJson("/api/supplier-payments/{$pay['id']}/approve")->assertNotFound();
        $this->as($this->ownerA)->postJson("/api/supplier-payments/{$pay['id']}/approve")->assertOk();
        $this->assertSame(0, $this->as($this->ownerA)->getJson("/api/suppliers/{$sa['id']}")->json('balance_cents'));
        $this->assertSame('paid', $this->as($this->ownerA)->getJson("/api/supplier-bills/{$bill['id']}")->json('status'));

        // school B's balance sheet knows nothing of school A's payables
        $this->as($this->ownerB)->getJson('/api/reports/balance-sheet?school_id='.$this->b->id)->assertOk()->assertJsonPath('liabilities.payables.amount_cents', 0);

        // goods received add to this school's stock
        $item = InventoryItem::create(['school_id' => $this->a->id, 'type' => 'consumable', 'name' => 'Maize', 'unit' => 'bag', 'quantity' => 0, 'is_active' => true]);
        $this->as($this->accountantA)->postJson('/api/goods-receipts', [
            'supplier_id' => $sa['id'], 'receipt_date' => now()->toDateString(),
            'items' => [['inventory_item_id' => $item->id, 'quantity' => 40, 'unit_cost_cents' => 8000000]],
        ])->assertCreated()->assertJsonPath('grn_number', 'GRN-0001');
        $this->assertEquals(40, $item->fresh()->quantity);

        // school B cannot receive stock against school A's supplier
        $this->as($this->ownerB)->postJson('/api/goods-receipts', [
            'supplier_id' => $sa['id'], 'receipt_date' => now()->toDateString(),
            'items' => [['inventory_item_id' => $item->id, 'quantity' => 1]],
        ])->assertNotFound();
    }
}
