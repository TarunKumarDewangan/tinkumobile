<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;
use App\Models\User;
use App\Models\Shop;
use App\Models\Entity;
use App\Models\Ledger;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Models\PurchaseInvoice;
use App\Models\RechargePurchase;
use App\Models\RechargeSale;

/**
 * Recharge section: a recharge purchase/sale can be deleted completely —
 * record, payment and ledger rows — without touching a real bill that has
 * the same id (recharges share the PURCHASE/SALE ledger voucher type).
 */
class RechargeDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Shop::create(['name' => 'Main', 'address' => 'x', 'phone' => '1234567890', 'is_main' => true]);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
    }

    private function pin(): array
    {
        $t = 'pin-' . uniqid();
        Cache::put("pin_token:{$t}", $this->owner->id, 60);
        return ['X-Pin-Token' => $t];
    }

    public function test_deleting_a_recharge_purchase_removes_it_completely_but_not_a_bill_with_the_same_id()
    {
        // a real purchase bill #1 from another supplier, with its ledger row
        $real = Supplier::create(['name' => 'REAL SUPPLIER', 'phone' => '9000000000', 'address' => 'x']);
        Entity::firstOrCreate(['name' => 'REAL SUPPLIER'], ['type' => 'SUPPLIER', 'opening_balance' => 0, 'balance_type' => 'PAYABLE']);
        $bill = PurchaseInvoice::create([
            'invoice_no' => 'PUR-REAL', 'shop_id' => $this->shop->id, 'supplier_id' => $real->id, 'user_id' => $this->owner->id,
            'purchase_date' => now()->toDateString(), 'total_amount' => 5000, 'grand_total' => 5000, 'status' => 'received',
        ]);
        $this->assertSame(1, $bill->id);
        $this->assertSame(1, Ledger::where('voucher_type', 'PURCHASE')->where('voucher_id', 1)->count());

        // recharge purchase #1 from DEMO1
        $demo = Entity::create(['name' => 'DEMO1', 'type' => 'DISTRIBUTOR', 'opening_balance' => 0, 'balance_type' => 'PAYABLE']);
        $this->actingAs($this->owner)->postJson('/api/recharge-purchases', [
            'supplier_id' => "entity-{$demo->id}", 'operator' => 'JIO', 'amount' => 10300,
            'cost_price' => 10000, 'purchase_date' => now()->toDateString(), 'payment_mode' => 'CASH',
        ])->assertCreated();
        $rp = RechargePurchase::first();
        $this->assertSame(1, $rp->id);
        // posting the recharge must not touch the bill's ledger row
        $this->assertSame(1, Ledger::where('voucher_type', 'PURCHASE')->where('voucher_id', 1)->count());

        // needs the PIN
        $this->actingAs($this->owner)->deleteJson("/api/recharge-purchases/{$rp->id}")->assertForbidden();

        $this->actingAs($this->owner)->withHeaders($this->pin())->deleteJson("/api/recharge-purchases/{$rp->id}")->assertOk();

        $this->assertSame(0, RechargePurchase::count());
        $this->assertSame(0, Transaction::withTrashed()->where('entity_type', RechargePurchase::class)->count());
        $this->assertSame(0, Ledger::withTrashed()->where('entity_id', $demo->id)->count());
        // the real bill #1 keeps its ledger row
        $row = Ledger::where('voucher_type', 'PURCHASE')->where('voucher_id', 1)->first();
        $this->assertNotNull($row);
        $this->assertSame('Purchase Invoice: #PUR-REAL', $row->particulars);
    }

    public function test_deleting_a_recharge_sale_removes_it_and_its_receipt()
    {
        $this->actingAs($this->owner)->postJson('/api/recharge-sales', [
            'customer_name' => 'DEMO', 'customer_phone' => '7000000001', 'mobile_number' => '7898108422',
            'operator' => 'JIO', 'amount' => 299, 'selling_price' => 299,
            'sale_date' => now()->toDateString(), 'payment_mode' => 'CASH',
        ])->assertCreated();
        $sale = RechargeSale::first();
        $this->assertGreaterThan(0, Ledger::count());

        $this->actingAs($this->owner)->withHeaders($this->pin())->deleteJson("/api/recharge-sales/{$sale->id}")->assertOk();

        $this->assertSame(0, RechargeSale::count());
        $this->assertSame(0, Transaction::withTrashed()->where('entity_type', RechargeSale::class)->count());
        $this->assertSame(0, Ledger::withTrashed()->where('particulars', 'like', '%Recharge sale%')->count());
    }

    public function test_staff_cannot_delete()
    {
        $staff = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false]);
        $customer = \App\Models\Customer::create(['name' => 'WALKIN', 'phone' => '7000000009']);
        $sale = RechargeSale::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'customer_id' => $customer->id, 'mobile_number' => '7898108422',
            'operator' => 'JIO', 'amount' => 10, 'selling_price' => 10, 'sale_date' => now()->toDateString(),
        ]);
        $t = 'pin-staff';
        Cache::put("pin_token:{$t}", $staff->id, 60);
        $this->actingAs($staff)->withHeaders(['X-Pin-Token' => $t])->deleteJson("/api/recharge-sales/{$sale->id}")->assertForbidden();
        $this->assertSame(1, RechargeSale::count());
    }

    public function test_migration_moves_old_recharge_rows_to_their_own_type()
    {
        $demo = Entity::create(['name' => 'DEMO1', 'type' => 'DISTRIBUTOR', 'opening_balance' => 0, 'balance_type' => 'PAYABLE']);
        $this->actingAs($this->owner)->postJson('/api/recharge-purchases', [
            'supplier_id' => "entity-{$demo->id}", 'operator' => 'JIO', 'amount' => 10300,
            'cost_price' => 10000, 'purchase_date' => now()->toDateString(), 'payment_mode' => 'CASH',
        ])->assertCreated();
        // make it look like a row posted before the change, next to a real bill row with the same id
        Ledger::where('voucher_type', 'RECHARGE_PURCHASE')->update(['voucher_type' => 'PURCHASE']);
        Ledger::create(['entity_id' => $demo->id, 'date' => now()->toDateString(), 'voucher_type' => 'PURCHASE',
            'voucher_id' => 1, 'particulars' => 'Purchase Invoice: #PUR-X', 'debit' => 0, 'credit' => 50]);

        (require database_path('migrations/2026_12_01_000000_give_recharge_ledger_rows_their_own_voucher_type.php'))->up();

        $this->assertSame(1, Ledger::where('voucher_type', 'RECHARGE_PURCHASE')->count());
        $this->assertSame('Purchase Invoice: #PUR-X', Ledger::where('voucher_type', 'PURCHASE')->value('particulars'));
    }
}
