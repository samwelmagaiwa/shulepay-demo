<?php

namespace Tests\Feature;

use App\Actions\ProvisionSchool;
use App\Models\ExpenseCategory;
use App\Models\GoodsReceipt;
use App\Models\School;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierDocument;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Services\Suppliers\SupplierAccess;
use App\Services\TenancyManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Who may do what in the supplier module, checked action by action for every role:
 * the superadmin controls every school, the owner can do everything in theirs, the accountant
 * gets only what the owner (or superadmin) switched on, and nobody else gets in at all.
 *
 * Runs in two real school databases and drops them afterwards.
 */
class SupplierAccessMatrixTest extends TestCase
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
        User::where('email', 'like', '%@matrix-test.local')->forceDelete();

        parent::tearDown();
    }

    private function school(string $tag): School
    {
        $slug = 'test-acl-'.$tag.'-'.substr(md5(uniqid()), 0, 5);
        $school = School::create(['name' => "ACL {$tag}", 'code' => 'AC'.rand(10, 99).strtoupper($tag), 'slug' => $slug, 'level' => 'primary', 'email' => "admin.{$slug}@test.local"]);
        app(ProvisionSchool::class)->execute($school, trialDays: 30, trialPlan: 'enterprise');
        Subscription::where('school_id', $school->id)->update(['status' => 'active', 'plan' => 'enterprise', 'starts_at' => now()->subDays(40), 'expires_at' => now()->addYear()]);

        return $this->schools[] = $school;
    }

    private function user(string $role, ?School $school): User
    {
        $u = User::create([
            'name' => ucfirst($role), 'email' => $role.'.'.uniqid().'@matrix-test.local', 'password' => Hash::make('password'),
            'school_id' => $school?->id, 'is_active' => true,
        ]);
        $u->syncRoles([$role]);

        return $u;
    }

    public function test_every_role_can_do_exactly_what_it_has_been_given(): void
    {
        config(['app.debug' => true]);
        foreach (['superadmin', 'admin', 'accountant', 'teacher_pri', 'head_teacher', 'parent'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $a = $this->school('a');
        $b = $this->school('b');
        $super = $this->user('superadmin', null);
        $ownerA = $this->user('admin', $a);
        $accA = $this->user('accountant', $a);
        $ownerB = $this->user('admin', $b);
        $accB = $this->user('accountant', $b);
        $teacher = $this->user('teacher_pri', $a);
        $head = $this->user('head_teacher', $a);
        $parent = $this->user('parent', $a);

        $tenancy = app(TenancyManager::class);
        $tenant = function (School $school, callable $fn) use ($tenancy) {
            $tenancy->initialize($school->fresh());
            try {
                return $fn();
            } finally {
                $tenancy->end();
            }
        };
        $as = fn (User $u, School $school) => $this->actingAs($u)->withHeaders(['X-School-Slug' => $school->slug]);

        // ── one fresh target per attempt, because a successful action changes it ──
        $target = function (string $action) use ($tenant, $a): array {
            return $tenant($a, function () use ($action) {
                $cat = ExpenseCategory::first() ?? ExpenseCategory::create(['name' => 'Supplies', 'type' => 'operational']);
                $make = fn () => Supplier::create(['name' => 'ACL '.uniqid(), 'code' => 'T'.uniqid(), 'status' => 'active', 'phone' => '0712345678']);
                $s = $make();
                $bill = fn () => SupplierBill::create([
                    'supplier_id' => $s->id, 'bill_number' => 'B'.uniqid(), 'bill_date' => now()->toDateString(), 'subtotal_cents' => 100000, 'vat_cents' => 0,
                    'total_cents' => 100000, 'paid_cents' => 0, 'status' => 'pending_approval', 'expense_category_id' => $cat->id,
                ]);
                $payment = fn (string $status) => SupplierPayment::create([
                    'supplier_id' => $s->id, 'amount_cents' => 1000, 'wht_cents' => 0, 'method' => 'cash', 'payment_date' => now()->toDateString(), 'status' => $status,
                ]);

                return match ($action) {
                    'bill_approve' => ['POST', "/api/supplier-bills/{$bill()->id}/approve", []],
                    'payment_approve' => ['POST', "/api/supplier-payments/{$payment('pending_approval')->id}/approve", []],
                    'payment_void' => ['POST', "/api/supplier-payments/{$payment('approved')->id}/void", ['reason' => 'test']],
                    'bill_cancel' => ['POST', "/api/supplier-bills/{$bill()->id}/cancel", ['reason' => 'test']],
                    'grn_void' => ['POST', '/api/goods-receipts/'.GoodsReceipt::create(['supplier_id' => $s->id, 'grn_number' => 'G'.uniqid(), 'receipt_date' => now()->toDateString(), 'status' => 'received'])->id.'/void', ['reason' => 'test']],
                    'supplier_merge' => ['POST', "/api/suppliers/{$s->id}/merge", ['from_id' => $make()->id]],
                    'supplier_deactivate' => ['POST', "/api/suppliers/{$s->id}/status", ['status' => 'inactive']],
                    'document_delete' => ['DELETE', '/api/suppliers/documents/'.SupplierDocument::create(['supplier_id' => $s->id, 'type' => 'other'])->id, []],
                };
            });
        };
        $attempt = function (User $u, string $action) use ($as, $a, $target): int {
            [$method, $url, $body] = $target($action);

            return $as($u, $a)->json($method, $url, $body)->getStatusCode();
        };

        $defaults = ['bill_approve' => false, 'payment_approve' => false, 'payment_void' => false, 'bill_cancel' => true,
            'grn_void' => true, 'supplier_merge' => false, 'supplier_deactivate' => true, 'document_delete' => true];
        $this->assertSame(array_keys($defaults), SupplierAccess::ACTIONS, 'this test must cover every action the module knows');

        // ── superadmin and owner: everything, always ──────────────────────────
        foreach ($defaults as $action => $_) {
            $this->assertSame(200, $attempt($super, $action), "superadmin must be able to {$action}");
            $this->assertSame(200, $attempt($ownerA, $action), "owner must be able to {$action}");
        }
        $permsOf = fn (User $u, School $s) => $as($u, $s)->getJson('/api/suppliers/permissions');
        $this->assertTrue($permsOf($super, $a)->assertOk()->json('is_owner'));
        $this->assertSame(array_fill_keys(array_keys($defaults), true), $permsOf($super, $a)->json('can'));
        $this->assertSame(array_fill_keys(array_keys($defaults), true), $permsOf($ownerA, $a)->json('can'));

        // ── accountant, as shipped ──────────────────────────────────────────────
        $this->assertSame($defaults, $permsOf($accA, $a)->assertOk()->json('can'));
        foreach ($defaults as $action => $allowed) {
            $this->assertSame($allowed ? 200 : 403, $attempt($accA, $action), "accountant by default: {$action}");
        }

        // ── the superadmin, from outside the school, hands everything over ────
        $all = fn (bool $on) => ['accountant_can' => array_fill_keys(array_keys($defaults), $on)];
        $as($super, $a)->putJson('/api/suppliers/settings', $all(true))->assertOk();
        foreach ($defaults as $action => $_) {
            $this->assertSame(200, $attempt($accA, $action), "accountant with everything switched on: {$action}");
        }
        $this->assertSame(array_fill_keys(array_keys($defaults), true), $permsOf($accA, $a)->json('can'));

        // ── ...and takes everything back: only the everyday work remains ──────
        $as($super, $a)->putJson('/api/suppliers/settings', $all(false))->assertOk();
        foreach ($defaults as $action => $_) {
            $this->assertSame(403, $attempt($accA, $action), "accountant with everything switched off: {$action}");
        }
        // adding a supplier is everyday work and stays open
        $as($accA, $a)->postJson('/api/suppliers', [
            'name' => 'Everyday Co', 'supplier_category_id' => $as($accA, $a)->getJson('/api/suppliers/categories')->json('0.id'), 'phone' => '0788123456',
        ])->assertCreated();

        // ── the accountant never changes access, not even their own ───────────
        $as($accA, $a)->putJson('/api/suppliers/settings', $all(true))->assertForbidden();
        $this->assertSame(array_fill_keys(array_keys($defaults), false), $permsOf($accA, $a)->json('can'));

        // the owner changes it for their school; one school's switches never touch another's
        $as($ownerA, $a)->putJson('/api/suppliers/settings', ['accountant_can' => ['bill_approve' => true]])->assertOk();
        $this->assertTrue($permsOf($accA, $a)->json('can.bill_approve'));
        $this->assertSame($defaults, $permsOf($accB, $b)->assertOk()->json('can'), 'school B still has its own defaults');
        $as($ownerB, $b)->putJson('/api/suppliers/settings', ['accountant_can' => ['payment_void' => true]])->assertOk();
        $this->assertTrue($permsOf($accB, $b)->json('can.payment_void'));
        $this->assertFalse($permsOf($accA, $a)->json('can.payment_void'), 'school A is not affected by school B');
        $as($super, $b)->putJson('/api/suppliers/settings', $all(false))->assertOk();
        $this->assertFalse($permsOf($accB, $b)->json('can.payment_void'));
        $this->assertTrue($permsOf($accA, $a)->json('can.bill_approve'), 'switching school B off left school A alone');

        // ── nobody else gets in: teachers, heads and parents ──────────────────
        foreach ([$teacher, $head, $parent] as $outsider) {
            $as($outsider, $a)->getJson('/api/suppliers/permissions')->assertForbidden();
            $as($outsider, $a)->getJson('/api/suppliers')->assertForbidden();
            $as($outsider, $a)->postJson('/api/supplier-payments', ['supplier_id' => 1, 'amount_cents' => 1, 'method' => 'cash', 'payment_date' => now()->toDateString()])->assertForbidden();
            $as($outsider, $a)->putJson('/api/suppliers/settings', $all(true))->assertForbidden();
            foreach ($defaults as $action => $_) {
                $this->assertSame(403, $attempt($outsider, $action), "{$outsider->getRoleNames()->first()} must not be able to {$action}");
            }
        }
    }
}
