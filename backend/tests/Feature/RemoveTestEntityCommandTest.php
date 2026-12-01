<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\Shop;
use App\Models\Entity;
use App\Models\Ledger;
use App\Models\Customer;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Models\RechargePurchase;
use App\Models\RechargeSale;

class RemoveTestEntityCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $shop = Shop::create(['name' => 'Main', 'address' => 'x', 'phone' => '1234567890', 'is_main' => true]);
        $this->owner = User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]);
    }

    private function recharge(string $supplierName, string $customerName, float $cost, float $charged): void
    {
        $e = Entity::firstOrCreate(['name' => $supplierName], ['type' => 'DISTRIBUTOR', 'opening_balance' => 0, 'balance_type' => 'PAYABLE']);
        $this->actingAs($this->owner)->postJson('/api/recharge-purchases', [
            'supplier_id' => "entity-{$e->id}", 'operator' => 'JIO', 'amount' => $cost + 300,
            'cost_price' => $cost, 'purchase_date' => now()->toDateString(), 'payment_mode' => 'CASH',
        ])->assertCreated();
        $this->actingAs($this->owner)->postJson('/api/recharge-sales', [
            'customer_name' => $customerName, 'customer_phone' => (string) random_int(7000000000, 7999999999),
            'mobile_number' => '7898108422', 'operator' => 'JIO', 'amount' => $charged, 'selling_price' => $charged,
            'sale_date' => now()->toDateString(), 'payment_mode' => 'CASH',
        ])->assertCreated();
    }

    public function test_dry_run_lists_and_force_removes_only_the_test_party()
    {
        $this->recharge('REAL DISTRIBUTOR', 'REAL CUSTOMER', 5000, 199);
        $this->recharge('DEMO1', 'DEMO', 10000, 299);

        $before = [RechargePurchase::count(), RechargeSale::count(), Transaction::count(), Ledger::count()];
        $this->artisan('test-data:remove-entity', ['name' => ['DEMO1', 'DEMO']])
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();
        $this->assertSame($before, [RechargePurchase::count(), RechargeSale::count(), Transaction::count(), Ledger::count()]);

        $this->artisan('test-data:remove-entity', ['name' => ['DEMO1', 'DEMO'], '--force' => true])->assertSuccessful();

        $this->assertNull(Entity::withTrashed()->where('name', 'DEMO1')->first());
        $this->assertNull(Entity::withTrashed()->where('name', 'DEMO')->first());
        $this->assertNull(Supplier::withTrashed()->where('name', 'DEMO1')->first());
        $this->assertNull(Customer::withTrashed()->where('name', 'DEMO')->first());
        $this->assertSame(1, RechargePurchase::count());
        $this->assertSame(1, RechargeSale::count());
        $this->assertSame(0, Ledger::withTrashed()->where('particulars', 'like', '%DEMO%')->orWhere('particulars', 'like', '%10300%')->count());
        $this->assertSame(0, Transaction::withTrashed()->where('amount', 10000)->orWhere('amount', 299)->count());

        // the real party is untouched
        $real = Entity::where('name', 'REAL DISTRIBUTOR')->first();
        $this->assertNotNull($real);
        $this->assertSame(2, Ledger::where('entity_id', $real->id)->count()); // purchase + payment
        $this->assertSame(2, Transaction::whereIn('amount', [5000, 199])->count());
    }

    public function test_refuses_a_party_with_real_bills()
    {
        $this->recharge('DEMO1', 'DEMO', 10000, 299);
        $customer = Customer::where('name', 'DEMO')->first();
        \App\Models\SaleInvoice::create([
            'invoice_no' => 'S-REAL', 'shop_id' => $this->owner->shop_id, 'customer_id' => $customer->id,
            'user_id' => $this->owner->id, 'sale_date' => now()->toDateString(),
            'total_amount' => 100, 'grand_total' => 100, 'total_paid' => 100, 'payment_method' => 'cash', 'bill_type' => 'kaccha',
        ]);

        $this->artisan('test-data:remove-entity', ['name' => ['DEMO'], '--force' => true])
            ->expectsOutputToContain('real business')
            ->assertFailed();
        $this->assertNotNull(Customer::where('name', 'DEMO')->first());
        $this->assertSame(1, RechargeSale::count());
    }
}
