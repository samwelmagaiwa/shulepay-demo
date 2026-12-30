<?php

namespace Tests\Feature;

use App\Actions\ProvisionSchool;
use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\School;
use App\Models\SchoolNotification;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Suppliers\SupplierNotifier;
use App\Services\TenancyManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The supplier module end to end, inside a real per-school tenant database: a supplier is
 * recorded, billed, the owner approves the bill, the accountant pays it (within or above the
 * school's approval limit), payments are voided, stock is received and the reports agree.
 *
 * Like the other tenant tests it uses no RefreshDatabase and drops its school afterwards.
 */
class SupplierPurchasingTest extends TestCase
{
    private ?School $school = null;

    protected function tearDown(): void
    {
        $tenancy = app(TenancyManager::class);
        if ($tenancy->isInitialized()) {
            $tenancy->end();
        }

        if ($this->school) {
            $school = $this->school->fresh();
            if ($school?->database) {
                try {
                    DB::connection('mysql')->statement("DROP DATABASE IF EXISTS `{$school->database}`");
                } catch (\Throwable) {
                    // best-effort
                }
            }
            Subscription::where('school_id', $this->school->id)->delete();
            User::where('school_id', $this->school->id)->forceDelete();
            $school?->forceDelete();
        }

        parent::tearDown();
    }

    public function test_supplier_bills_payments_approvals_and_goods_receipts(): void
    {
        config(['app.debug' => true]);
        foreach (['superadmin', 'admin', 'accountant', 'owner', 'teacher', 'teacher_pri', 'parent'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $slug = 'test-sup-'.substr(md5(uniqid()), 0, 6);
        $this->school = School::create([
            'name' => 'Supplier Test School', 'code' => 'SUP'.rand(100, 999), 'slug' => $slug,
            'level' => 'primary', 'email' => "admin.{$slug}@test.local",
        ]);
        app(ProvisionSchool::class)->execute($this->school, trialDays: 30, trialPlan: 'enterprise');
        Subscription::where('school_id', $this->school->id)->update([
            'status' => 'active', 'plan' => 'enterprise', 'starts_at' => now()->subDays(40), 'expires_at' => now()->addYear(),
        ]);

        $owner = User::create(['name' => 'Owner', 'email' => "owner.{$slug}@test.local", 'password' => Hash::make('password'), 'school_id' => $this->school->id, 'is_active' => true]);
        $owner->syncRoles(['admin']);
        $accountant = User::create(['name' => 'Accountant', 'email' => "acc.{$slug}@test.local", 'password' => Hash::make('password'), 'school_id' => $this->school->id, 'is_active' => true]);
        $accountant->syncRoles(['accountant']);

        $tenancy = app(TenancyManager::class);
        $tenancy->initialize($this->school->fresh());
        $category = ExpenseCategory::create(['name' => 'Supplies', 'type' => 'operational']);
        $chalk = InventoryItem::create(['type' => 'consumable', 'name' => 'Chalk', 'unit' => 'box', 'quantity' => 0, 'reorder_level' => 5, 'is_active' => true]);
        $fixed = InventoryItem::create(['type' => 'fixed_asset', 'name' => 'Projector', 'quantity' => 1, 'is_active' => true]);
        $tenancy->end();

        // Older school databases still carry a required expenses.spent_at next to expense_date. Simulate
        // one and apply the fix migration; approving a bill (which books an expense) must still work.
        $tenant = fn (callable $fn) => (function () use ($tenancy, $fn) {
            $tenancy->initialize($this->school->fresh());
            try {
                return $fn();
            } finally {
                $tenancy->end();
            }
        })();
        $tenant(function () {
            DB::connection('tenant')->statement('ALTER TABLE `expenses` ADD `spent_at` DATE NOT NULL');
            (require database_path('migrations/tenant/2026_10_17_110000_make_expenses_spent_at_nullable.php'))->up();
        });

        $as = fn (User $u) => $this->actingAs($u)->withHeaders(['X-School-Slug' => $slug]);
        $tenant = fn (callable $fn) => (function () use ($tenancy, $fn) {
            $tenancy->initialize($this->school->fresh());
            try {
                return $fn();
            } finally {
                $tenancy->end();
            }
        })();

        // ── categories are seeded in the school's own language ───────────────
        $cats = $as($accountant)->getJson('/api/suppliers/categories')->assertOk()->json();
        $this->assertCount(11, $cats);
        $this->assertSame('Stationery & office supplies', $cats[0]['label']);
        $sw = $as($accountant)->withHeaders(['X-Locale' => 'sw'])->getJson('/api/suppliers/categories')->assertOk()->json();
        $this->assertSame('Vifaa vya kuandikia na ofisi', $sw[0]['label']);

        // ── a supplier, with a duplicate warning ─────────────────────────────
        $supplier = $as($accountant)->postJson('/api/suppliers', [
            'name' => 'Kilimo Stationers', 'phone' => '0712345678', 'tin' => '123-456-789', 'supplier_category_id' => $cats[0]['id'],
            'vat_registered' => true, 'vrn' => '40-012345-K', 'wht_applicable' => true, 'wht_type' => 'goods', 'payment_terms_days' => 30,
            'mobile_money_provider' => 'mpesa', 'mobile_money_number' => '0712345678',
        ])->assertCreated()->json();
        $this->assertSame('SUP-0001', $supplier['code']);
        $this->assertSame(0, $supplier['balance_cents']);

        $twin = ['name' => 'kilimo stationers', 'supplier_category_id' => $cats[0]['id'], 'phone' => '0712345678'];
        $as($accountant)->postJson('/api/suppliers', $twin)->assertStatus(409)->assertJsonCount(1, 'duplicates');
        $as($accountant)->postJson('/api/suppliers', $twin + ['confirm_duplicate' => true])->assertCreated();
        $as($accountant)->postJson('/api/suppliers', ['name' => 'Bad Phone', 'phone' => 'abc', 'supplier_category_id' => $cats[0]['id']])->assertStatus(422);
        $sid = $supplier['id'];

        // ── rules: only the owner changes the approval limit ────────────────
        $this->assertSame(50000000, $as($accountant)->getJson('/api/suppliers/settings')->assertOk()->json('payment_approval_limit_cents'));
        $as($accountant)->putJson('/api/suppliers/settings', ['payment_approval_limit_cents' => 1])->assertForbidden();

        // ── a bill owes nothing until the owner approves it ─────────────────
        $billBody = fn (array $over = []) => array_merge([
            'supplier_id' => $sid, 'bill_number' => 'INV-001', 'bill_date' => now()->toDateString(),
            'expense_category_id' => $category->id,
            'items' => [
                ['description' => 'Exercise books', 'quantity' => 10, 'unit' => 'dozen', 'unit_price_cents' => 500000],
                ['description' => 'Printer paper', 'quantity' => 2, 'unit' => 'carton', 'unit_price_cents' => 25000000],
            ],
        ], $over);

        $bill = $as($accountant)->postJson('/api/supplier-bills', $billBody())->assertCreated()->json();
        $this->assertSame('pending_approval', $bill['status']);
        $this->assertSame(55000000, $bill['subtotal_cents']);
        $this->assertSame(9900000, $bill['vat_cents'], '18% VAT because the supplier is VAT-registered');
        $this->assertSame(64900000, $bill['total_cents']);
        $this->assertSame(now()->addDays(30)->toDateString(), substr($bill['due_date'], 0, 10), 'due date follows the supplier payment terms');
        $this->assertSame(0, $as($accountant)->getJson("/api/suppliers/{$sid}")->json('balance_cents'));
        $as($accountant)->postJson('/api/supplier-bills', $billBody())->assertStatus(422); // same number twice
        $bid = $bill['id'];

        $as($accountant)->postJson("/api/supplier-bills/{$bid}/approve")->assertForbidden();
        $as($owner)->postJson("/api/supplier-bills/{$bid}/approve")->assertOk()->assertJsonPath('status', 'approved');
        $this->assertSame(64900000, $as($accountant)->getJson("/api/suppliers/{$sid}")->json('balance_cents'));
        $as($owner)->postJson("/api/supplier-bills/{$bid}/approve")->assertStatus(422); // not approved twice

        $expense = $tenant(fn () => Expense::where('supplier_bill_id', $bid)->first());
        $this->assertNotNull($expense, 'an approved bill is booked as an expense');
        $this->assertSame('credit', $expense->payment_mode);
        $this->assertSame(64900000, $expense->amount_cents->cents());
        $this->assertSame('approved', $expense->status);
        $as($accountant)->putJson("/api/supplier-bills/{$bid}", $billBody())->assertStatus(422); // locked once approved

        // ── a payment inside the limit is approved at once ──────────────────
        $pay1 = $as($accountant)->postJson('/api/supplier-payments', [
            'supplier_id' => $sid, 'amount_cents' => 10000000, 'method' => 'mpesa', 'reference' => 'MP123', 'payment_date' => now()->toDateString(),
        ])->assertCreated()->json();
        $this->assertSame('approved', $pay1['status']);
        $this->assertSame(54900000, $as($accountant)->getJson("/api/suppliers/{$sid}")->json('balance_cents'));
        $this->assertSame('part_paid', $as($accountant)->getJson("/api/supplier-bills/{$bid}")->json('status'));

        // ── above the limit it waits for the owner and moves nothing ────────
        $pay2 = $as($accountant)->postJson('/api/supplier-payments', [
            'supplier_id' => $sid, 'amount_cents' => 54900000, 'method' => 'bank', 'payment_date' => now()->toDateString(),
        ])->assertCreated()->json();
        $this->assertSame('pending_approval', $pay2['status']);
        $this->assertSame(54900000, $as($accountant)->getJson("/api/suppliers/{$sid}")->json('balance_cents'), 'a pending payment must not reduce the debt');
        $as($accountant)->postJson("/api/supplier-payments/{$pay2['id']}/approve")->assertForbidden();
        $as($owner)->postJson("/api/supplier-payments/{$pay2['id']}/approve")->assertOk()->assertJsonPath('status', 'approved');
        $this->assertSame(0, $as($accountant)->getJson("/api/suppliers/{$sid}")->json('balance_cents'));
        $this->assertSame('paid', $as($accountant)->getJson("/api/supplier-bills/{$bid}")->json('status'));

        // a bill that has payments cannot be cancelled
        $as($accountant)->postJson("/api/supplier-bills/{$bid}/cancel", ['reason' => 'mistake'])->assertStatus(422);

        // ── voiding puts the debt back; only the owner may ──────────────────
        $as($accountant)->postJson("/api/supplier-payments/{$pay2['id']}/void", ['reason' => 'bounced'])->assertForbidden();
        $as($owner)->postJson("/api/supplier-payments/{$pay2['id']}/void", ['reason' => 'bounced'])->assertOk()->assertJsonPath('status', 'void');
        $this->assertSame(54900000, $as($accountant)->getJson("/api/suppliers/{$sid}")->json('balance_cents'));
        $this->assertSame('part_paid', $as($accountant)->getJson("/api/supplier-bills/{$bid}")->json('status'));
        $as($owner)->postJson("/api/supplier-payments/{$pay2['id']}/void", ['reason' => 'again'])->assertStatus(422);

        // ── allocations are checked; extra money becomes an advance ────────
        $as($owner)->postJson('/api/supplier-payments', [
            'supplier_id' => $sid, 'amount_cents' => 1000, 'method' => 'cash', 'payment_date' => now()->toDateString(),
            'allocations' => [['supplier_bill_id' => $bid, 'amount_cents' => 2000]],
        ])->assertStatus(422);
        $as($owner)->postJson('/api/supplier-payments', [
            'supplier_id' => $sid, 'amount_cents' => 1000, 'method' => 'cash', 'payment_date' => now()->toDateString(),
            'allocations' => [['supplier_bill_id' => $bid, 'amount_cents' => 999999999]],
        ])->assertStatus(422);
        $adv = $as($owner)->postJson('/api/supplier-payments', [
            'supplier_id' => $sid, 'amount_cents' => 60000000, 'method' => 'cash', 'payment_date' => now()->toDateString(),
        ])->assertCreated()->json();
        $this->assertSame(-5100000, $as($owner)->getJson("/api/suppliers/{$sid}")->json('balance_cents'), 'overpaying leaves an advance');
        $as($owner)->postJson("/api/supplier-payments/{$adv['id']}/void", ['reason' => 'test'])->assertOk();
        $this->assertSame(54900000, $as($owner)->getJson("/api/suppliers/{$sid}")->json('balance_cents'));

        // ── withholding tax is suggested from the supplier + school rates ───
        $this->assertSame(0, $as($accountant)->getJson("/api/suppliers/{$sid}/wht-suggestion?amount_cents=50000000")->json('wht_cents'), 'below the WHT threshold');
        $this->assertSame(2400000, $as($accountant)->getJson("/api/suppliers/{$sid}/wht-suggestion?amount_cents=120000000")->json('wht_cents'), '2% of TZS 1.2m');
        $as($owner)->postJson('/api/supplier-payments', [
            'supplier_id' => $sid, 'amount_cents' => 1000, 'wht_cents' => 2000, 'method' => 'cash', 'payment_date' => now()->toDateString(),
        ])->assertStatus(422);

        // ── the owner can lower the limit: now a small payment waits too ────
        $as($owner)->putJson('/api/suppliers/settings', ['payment_approval_limit_cents' => 100])->assertOk();
        $small = $as($accountant)->postJson('/api/supplier-payments', [
            'supplier_id' => $sid, 'amount_cents' => 5000, 'method' => 'cash', 'payment_date' => now()->toDateString(),
        ])->assertCreated()->json();
        $this->assertSame('pending_approval', $small['status']);
        $as($owner)->postJson("/api/supplier-payments/{$small['id']}/reject", ['reason' => 'not authorised'])->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertSame(54900000, $as($owner)->getJson("/api/suppliers/{$sid}")->json('balance_cents'));
        $as($owner)->putJson('/api/suppliers/settings', ['payment_approval_limit_cents' => 50000000])->assertOk();

        // ── an overdue bill, rejected bills can be fixed and re-submitted ──
        $old = $as($accountant)->postJson('/api/supplier-bills', $billBody([
            'bill_number' => 'INV-OLD', 'bill_date' => now()->subDays(60)->toDateString(), 'due_date' => now()->subDays(40)->toDateString(),
            'vat_cents' => 0, 'items' => [['description' => 'Old stock', 'quantity' => 1, 'unit_price_cents' => 10000000]],
        ]))->assertCreated()->json();
        $as($owner)->postJson("/api/supplier-bills/{$old['id']}/reject", ['reason' => 'wrong price'])->assertOk()->assertJsonPath('status', 'rejected');
        $as($accountant)->putJson("/api/supplier-bills/{$old['id']}", $billBody([
            'bill_number' => 'INV-OLD', 'bill_date' => now()->subDays(60)->toDateString(), 'due_date' => now()->subDays(40)->toDateString(),
            'vat_cents' => 0, 'items' => [['description' => 'Old stock', 'quantity' => 1, 'unit_price_cents' => 8000000]],
        ]))->assertOk()->assertJsonPath('status', 'pending_approval')->assertJsonPath('total_cents', 8000000);
        $as($owner)->postJson("/api/supplier-bills/{$old['id']}/approve")->assertOk();

        $overview = $as($owner)->getJson('/api/suppliers/overview')->assertOk()->json();
        $this->assertSame(54900000 + 8000000, $overview['total_owed_cents']);
        $this->assertSame(8000000, $overview['overdue_cents']);
        $aging = $as($owner)->getJson('/api/suppliers/reports/aging')->assertOk()->json();
        $this->assertSame(8000000, $aging['totals']['d31_60']);
        $this->assertSame(54900000, $aging['totals']['current']);
        $this->assertSame(62900000, $aging['totals']['total_cents']);

        // auto-allocation pays the oldest (overdue) bill first
        $as($owner)->postJson('/api/supplier-payments', [
            'supplier_id' => $sid, 'amount_cents' => 8000000, 'method' => 'cash', 'payment_date' => now()->toDateString(),
        ])->assertCreated();
        $this->assertSame('paid', $as($owner)->getJson("/api/supplier-bills/{$old['id']}")->json('status'));
        $this->assertSame('part_paid', $as($owner)->getJson("/api/supplier-bills/{$bid}")->json('status'));

        // ── cancelling an unpaid bill takes the debt and the expense away ──
        $tmp = $as($accountant)->postJson('/api/supplier-bills', $billBody([
            'bill_number' => 'INV-CXL', 'vat_cents' => 0, 'items' => [['description' => 'x', 'quantity' => 1, 'unit_price_cents' => 3000000]],
        ]))->assertCreated()->json();
        $as($owner)->postJson("/api/supplier-bills/{$tmp['id']}/approve")->assertOk();
        $this->assertSame(54900000 + 3000000, $as($owner)->getJson("/api/suppliers/{$sid}")->json('balance_cents'));
        $as($owner)->postJson("/api/supplier-bills/{$tmp['id']}/cancel", ['reason' => 'entered twice'])->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertSame(54900000, $as($owner)->getJson("/api/suppliers/{$sid}")->json('balance_cents'));
        $this->assertSame(0, $tenant(fn () => Expense::where('supplier_bill_id', $tmp['id'])->count()));

        // ── statement and reports agree with the balance ───────────────────
        $st = $as($owner)->getJson("/api/suppliers/{$sid}/statement")->assertOk()->json();
        $this->assertSame(54900000, $st['closing_balance_cents']);
        $this->assertSame(64900000 + 8000000, $st['total_billed_cents']);
        $this->assertSame(10000000 + 8000000, $st['total_paid_cents']);

        $tax = $as($owner)->getJson('/api/suppliers/reports/tax')->assertOk()->json();
        $this->assertSame(9900000, $tax['total_vat_cents']);
        $spend = $as($owner)->getJson('/api/suppliers/reports/spend')->assertOk()->json();
        $this->assertSame(72900000, $spend['total_cents']);

        $bs = $as($owner)->getJson('/api/reports/balance-sheet')->assertOk()->json();
        $this->assertSame(54900000, $bs['liabilities']['payables']['amount_cents'], 'balance-sheet payables are the supplier balances');
        $cf = $as($owner)->getJson('/api/reports/cash-flow?from='.now()->subDays(90)->toDateString().'&to='.now()->toDateString())->assertOk()->json();
        $this->assertSame(18000000, $cf['operating']['supplier_payments'], 'cash out is the approved supplier payments');
        $this->assertSame(0, $cf['operating']['expense_payments'] ?? 0, 'credit bills are not cash out until paid');

        // ── goods received into stock ──────────────────────────────────────
        $grnBody = fn (array $over = []) => array_merge([
            'supplier_id' => $sid, 'receipt_date' => now()->toDateString(), 'delivery_note_no' => 'DN-77', 'supplier_bill_id' => $bid,
            'items' => [['inventory_item_id' => $chalk->id, 'quantity' => 20, 'unit_cost_cents' => 150000]],
        ], $over);
        $grn = $as($accountant)->postJson('/api/goods-receipts', $grnBody())->assertCreated()->json();
        $this->assertSame('GRN-0001', $grn['grn_number']);
        $this->assertEquals(20, $tenant(fn () => InventoryItem::find($chalk->id)->quantity));
        $this->assertSame(1, $tenant(fn () => InventoryTransaction::where('goods_receipt_id', $grn['id'])->where('type', 'in')->count()));
        $as($accountant)->postJson('/api/goods-receipts', $grnBody(['items' => [['inventory_item_id' => $fixed->id, 'quantity' => 1]]]))->assertStatus(422);

        $as($accountant)->postJson("/api/inventory/items/{$chalk->id}/transaction", ['type' => 'out', 'quantity' => 15, 'transaction_date' => now()->toDateString()]);
        $as($owner)->postJson("/api/goods-receipts/{$grn['id']}/void", ['reason' => 'sent back'])->assertStatus(422); // 15 already issued
        $as($accountant)->postJson("/api/inventory/items/{$chalk->id}/transaction", ['type' => 'in', 'quantity' => 15, 'transaction_date' => now()->toDateString()]);
        $as($owner)->postJson("/api/goods-receipts/{$grn['id']}/void", ['reason' => 'sent back'])->assertOk()->assertJsonPath('status', 'void');
        $this->assertEquals(0, $tenant(fn () => InventoryItem::find($chalk->id)->quantity));
        $as($owner)->postJson("/api/goods-receipts/{$grn['id']}/void", ['reason' => 'again'])->assertStatus(422);

        // ── documents and their expiry ──────────────────────────────────────
        $doc = $as($accountant)->postJson('/api/suppliers/documents', [
            'supplier_id' => $sid, 'type' => 'tax_clearance', 'expiry_date' => now()->addDays(10)->toDateString(),
        ])->assertCreated()->json();
        $this->assertSame('expiring', $doc['status']);
        $this->assertSame(10, $doc['days_left']);
        $this->assertSame(1, $as($accountant)->getJson("/api/suppliers/{$sid}")->json('summary.expiring_documents'));

        // ── a supplier with history is deactivated, one without is deleted ──
        $dupId = $tenant(fn () => Supplier::where('code', 'SUP-0002')->value('id'));
        $as($owner)->deleteJson("/api/suppliers/{$dupId}")->assertOk()->assertJsonPath('deactivated', false);
        $as($owner)->deleteJson("/api/suppliers/{$sid}")->assertOk()->assertJsonPath('deactivated', true);
        $this->assertSame('inactive', $as($owner)->getJson("/api/suppliers/{$sid}")->json('status'));
        $as($accountant)->postJson('/api/supplier-bills', $billBody(['bill_number' => 'INV-X']))->assertStatus(422); // inactive supplier

        // ── merge folds a duplicate's history into the kept supplier ────────
        // blank number boxes in the form arrive as null; the columns hold 0
        $a = $as($owner)->postJson('/api/suppliers', ['name' => 'Merge Keep Ltd', 'supplier_category_id' => $cats[0]['id'], 'phone' => '0755000111', 'payment_terms_days' => null, 'credit_limit_cents' => null, 'opening_balance_cents' => null])->assertCreated()->json();
        $this->assertSame(0, $a['payment_terms_days']);
        $b = $as($owner)->postJson('/api/suppliers', ['name' => 'Merge Dup Ltd', 'supplier_category_id' => $cats[0]['id'], 'phone' => '0755000222', 'opening_balance_cents' => 1000000])->assertCreated()->json();
        $this->assertSame(1000000, $b['balance_cents']);
        $as($owner)->postJson("/api/suppliers/{$a['id']}/merge", ['from_id' => $a['id']])->assertStatus(422);
        $as($accountant)->postJson("/api/suppliers/{$a['id']}/merge", ['from_id' => $b['id']])->assertForbidden();
        $as($owner)->postJson("/api/suppliers/{$a['id']}/merge", ['from_id' => $b['id']])->assertOk()->assertJsonPath('balance_cents', 1000000);
        $this->assertSame(0, $tenant(fn () => Supplier::where('id', $b['id'])->count()));

        // ── the statement prints in both languages ──────────────────────────
        foreach (['en', 'sw'] as $lang) {
            $pdf = $as($owner)->withHeaders(['X-Locale' => $lang])->get("/api/suppliers/{$sid}/statement/pdf?from=".now()->subDays(90)->toDateString())->assertOk();
            $this->assertStringStartsWith('%PDF', $pdf->getContent(), "statement PDF ({$lang})");
        }

        // ── expenses, assets and stock point at a supplier record ───────────
        $exp = $as($accountant)->postJson('/api/expenses', [
            'category_id' => $category->id, 'amount_cents' => 250000, 'description' => 'Bought chalk', 'expense_date' => now()->toDateString(),
            'vendor' => 'typed by hand', 'supplier_id' => $a['id'],
        ])->assertCreated()->json();
        $this->assertSame($a['id'], $exp['supplier_id']);
        $this->assertSame('Merge Keep Ltd', $exp['vendor'], 'the vendor text follows the chosen supplier');
        $as($accountant)->postJson('/api/expenses', [
            'category_id' => $category->id, 'amount_cents' => 1000, 'description' => 'Test expense', 'expense_date' => now()->toDateString(), 'supplier_id' => 999999,
        ])->assertNotFound();
        $billExpense = $tenant(fn () => Expense::where('supplier_bill_id', $bid)->value('id'));
        $as($owner)->deleteJson("/api/expenses/{$billExpense}")->assertStatus(422); // only by cancelling the bill

        $as($accountant)->postJson("/api/inventory/items/{$chalk->id}/transaction", [
            'type' => 'in', 'quantity' => 2, 'transaction_date' => now()->toDateString(), 'supplier_id' => $a['id'], 'delivery_note_no' => 'DN-9',
        ])->assertCreated();
        $this->assertSame($a['id'], $tenant(fn () => InventoryTransaction::where('delivery_note_no', 'DN-9')->value('supplier_id')));

        // ── the owner is told about approvals waiting ───────────────────────
        $this->assertGreaterThan(0, $tenant(fn () => SchoolNotification::where('type', 'supplier_bill_pending')->where('recipient_role', 'admin')->count()));
        $this->assertGreaterThan(0, $tenant(fn () => SchoolNotification::where('type', 'supplier_payment_pending')->where('recipient_role', 'admin')->count()));

        // ── document expiry notices are sent once per stage ─────────────────
        $sent = $tenant(fn () => SupplierNotifier::sendDueDocumentAlerts());
        $this->assertSame(1, $sent);
        $this->assertSame(0, $tenant(fn () => SupplierNotifier::sendDueDocumentAlerts()), 'no repeat on the same stage');
        $this->assertSame(2, $tenant(fn () => SchoolNotification::where('type', 'supplier_document_expiry')->count()), 'owner and accountant');
        $this->artisan('suppliers:document-alerts')->assertExitCode(0);

        // ── importing a supplier sheet: check first, then save ──────────────
        $csv = "name,category,phone,email,tin,contact_name,address,region,payment_terms_days,vat_registered,bank_name,bank_account_number,opening_balance_tzs\n"
            ."Fresh Foods,food,0755111222,,987-654-321,Mama Neema,Moshi,Kilimanjaro,14,yes,NMB,0123,150000\n"
            ."Merge Keep Ltd,food,0755000000,,,,,,,,,,0\n"
            ."Bad Phone Co,food,not-a-phone,,,,,,,,,,0\n";
        $upload = fn () => UploadedFile::fake()->createWithContent('suppliers.csv', $csv);
        $dry = $as($accountant)->post('/api/suppliers/import', ['file' => $upload(), 'dry_run' => 1], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame(1, $dry['to_create']);
        $this->assertSame(0, $dry['created']);
        $this->assertCount(2, $dry['problems']);
        $this->assertSame(0, $tenant(fn () => Supplier::where('name', 'Fresh Foods')->count()), 'a dry run saves nothing');
        $real = $as($accountant)->post('/api/suppliers/import', ['file' => $upload()], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame(1, $real['created']);
        $fresh = $tenant(fn () => Supplier::where('name', 'Fresh Foods')->first());
        $this->assertSame(15000000, (int) $fresh->balance_cents);
        $this->assertTrue((bool) $fresh->vat_registered);
        $this->assertNotNull($fresh->supplier_category_id);
        $as($accountant)->get('/api/suppliers/import/template')->assertOk();

        // ── tidy up the free-text vendor names already typed on records ─────
        $as($accountant)->postJson('/api/expenses', [
            'category_id' => $category->id, 'amount_cents' => 5000, 'description' => 'Tea', 'expense_date' => now()->toDateString(), 'vendor' => 'Mama Sam Shop',
        ])->assertCreated();
        $vendors = collect($as($accountant)->getJson('/api/suppliers/vendors')->assertOk()->json());
        $this->assertSame(1, $vendors->firstWhere('name', 'Mama Sam Shop')['expenses']);
        $linked = $as($accountant)->postJson('/api/suppliers/vendors/link', ['name' => 'Mama Sam Shop'])->assertOk()->json();
        $this->assertSame(1, $linked['linked']);
        $this->assertNull(collect($as($accountant)->getJson('/api/suppliers/vendors')->json())->firstWhere('name', 'Mama Sam Shop'));

        // ── a supplier record must be complete and consistent ───────────────
        $base = ['name' => 'Valid Co', 'supplier_category_id' => $cats[0]['id'], 'phone' => '0743518193'];
        $bad = fn (array $over, string $field) => $as($accountant)->postJson('/api/suppliers', array_merge($base, $over))
            ->assertStatus(422)->assertJsonValidationErrors($field);
        $bad(['supplier_category_id' => null], 'supplier_category_id');
        $bad(['phone' => null], 'phone');
        $bad(['phone' => '12'], 'phone');
        $bad(['contact_name' => '0743518193'], 'contact_name');
        $bad(['email' => 'nope'], 'email');
        $bad(['tin' => '12345'], 'tin');
        $bad(['vat_registered' => true, 'tin' => '123-456-789'], 'vrn');                    // VAT needs a VRN
        $bad(['vat_registered' => true, 'tin' => '123-456-789', 'vrn' => '354676'], 'vrn'); // ... in the right shape
        $bad(['vat_registered' => true, 'vrn' => '40-012345-K'], 'tin');                    // ... and a TIN
        $bad(['wht_applicable' => true, 'tin' => '123456789'], 'wht_type');
        $bad(['mobile_money_provider' => 'mpesa'], 'mobile_money_number');
        $bad(['mobile_money_number' => '0712345678'], 'mobile_money_provider');
        $bad(['bank_name' => 'NMB'], 'bank_account_number');
        $bad(['bank_account_number' => '123456789087'], 'bank_name');
        $bad(['bank_account_number' => '12ab', 'bank_name' => 'NMB'], 'bank_account_number');
        $bad(['preferred_method' => 'bank'], 'bank_name');                                   // paying by bank needs the details
        $bad(['preferred_method' => 'mpesa'], 'mobile_money_number');
        $bad(['payment_terms_days' => 999], 'payment_terms_days');
        $norm = $as($accountant)->postJson('/api/suppliers', array_merge($base, ['name' => 'Normalised Co', 'tin' => '546787634', 'vat_registered' => true, 'vrn' => '40012345k']))
            ->assertCreated()->json();
        $this->assertSame('546-787-634', $norm['tin'], 'a TIN is stored as 123-456-789');
        $this->assertSame('40-012345-K', $norm['vrn'], 'a VRN is stored as 40-012345-X');
        $as($accountant)->postJson('/api/suppliers', ['name' => 'Bare Minimum Co', 'supplier_category_id' => $cats[0]['id'], 'phone' => '+255 743 518 193'])->assertCreated(); // everything else optional

        // ── who may do what: the owner decides what the accountant can do ──────
        $perm = $as($accountant)->getJson('/api/suppliers/permissions')->assertOk()->json();
        $this->assertFalse($perm['is_owner']);
        $this->assertFalse($perm['can']['bill_approve']);
        $this->assertFalse($perm['can']['payment_approve']);
        $this->assertTrue($perm['can']['bill_cancel'], 'everyday actions are open to the accountant by default');
        $this->assertTrue($as($owner)->getJson('/api/suppliers/permissions')->json('is_owner'));
        $this->assertTrue($as($owner)->getJson('/api/suppliers/permissions')->json('can.supplier_merge'), 'the owner can always do everything');
        $this->assertFalse($as($accountant)->getJson('/api/suppliers/settings')->assertOk()->json('accountant_can.bill_approve'));
        $as($accountant)->putJson('/api/suppliers/settings', ['accountant_can' => ['bill_approve' => true]])->assertForbidden(); // only the owner changes access

        $roleBill = fn (string $no) => $as($accountant)->postJson('/api/supplier-bills', $billBody([
            'supplier_id' => $a['id'], 'bill_number' => $no, 'vat_cents' => 0,
            'items' => [['description' => 'Role check', 'quantity' => 1, 'unit_price_cents' => 1000000]],
        ]))->assertCreated()->json('id');

        $r1 = $roleBill('INV-ROLE-1');
        $as($accountant)->postJson("/api/supplier-bills/{$r1}/approve")->assertForbidden();
        $as($owner)->putJson('/api/suppliers/settings', ['accountant_can' => ['bill_approve' => true]])->assertOk()
            ->assertJsonPath('accountant_can.bill_approve', true)->assertJsonPath('accountant_can.payment_approve', false);
        $as($accountant)->postJson("/api/supplier-bills/{$r1}/approve")->assertOk()->assertJsonPath('status', 'approved'); // now delegated
        $as($owner)->putJson('/api/suppliers/settings', ['accountant_can' => ['bill_approve' => false]])->assertOk();
        $r2 = $roleBill('INV-ROLE-2');
        $as($accountant)->postJson("/api/supplier-bills/{$r2}/approve")->assertForbidden();                              // taken back
        $as($accountant)->postJson("/api/supplier-bills/{$r2}/reject", ['reason' => 'x'])->assertForbidden();

        // payment approval: without the right a big payment waits; with it, it does not
        $big = ['supplier_id' => $a['id'], 'amount_cents' => 60000000, 'method' => 'bank', 'payment_date' => now()->toDateString()];
        $held = $as($accountant)->postJson('/api/supplier-payments', $big)->assertCreated()->json();
        $this->assertSame('pending_approval', $held['status']);
        $as($owner)->putJson('/api/suppliers/settings', ['accountant_can' => ['payment_approve' => true, 'payment_void' => false]])->assertOk();
        $as($accountant)->postJson("/api/supplier-payments/{$held['id']}/approve")->assertOk()->assertJsonPath('status', 'approved');
        $free = $as($accountant)->postJson('/api/supplier-payments', $big)->assertCreated()->json();
        $this->assertSame('approved', $free['status'], 'with payment-approval rights the limit does not hold a payment back');
        $as($accountant)->postJson("/api/supplier-payments/{$free['id']}/void", ['reason' => 'x'])->assertForbidden();
        $as($owner)->putJson('/api/suppliers/settings', ['accountant_can' => ['payment_void' => true]])->assertOk();
        $as($accountant)->postJson("/api/supplier-payments/{$free['id']}/void", ['reason' => 'test'])->assertOk()->assertJsonPath('status', 'void');
        $as($accountant)->postJson("/api/supplier-payments/{$held['id']}/void", ['reason' => 'test'])->assertOk();

        // switching an everyday action off takes it from the accountant; merge can be handed over too
        $as($owner)->putJson('/api/suppliers/settings', ['accountant_can' => ['document_delete' => false, 'supplier_merge' => true]])->assertOk();
        $as($accountant)->deleteJson("/api/suppliers/documents/{$doc['id']}")->assertForbidden();
        $as($owner)->putJson('/api/suppliers/settings', ['accountant_can' => ['document_delete' => true, 'supplier_merge' => false, 'payment_approve' => false, 'payment_void' => false]])->assertOk();

        // every action above left an audit trail
        $this->assertGreaterThan(10, $tenant(fn () => AuditLog::count()));

        // ── the Swahili messages reach the user ─────────────────────────────
        $msg = $as($owner)->withHeaders(['X-Locale' => 'sw'])->postJson("/api/supplier-payments/{$pay2['id']}/approve")->assertStatus(422)->json();
        $this->assertSame('Malipo haya hayasubiri idhini.', $msg['errors']['status'][0] ?? $msg['message']);
    }
}
