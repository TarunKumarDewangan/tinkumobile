<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Entity;
use App\Models\SaleInvoice;
use App\Models\Shop;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Daybook keeps a bill and its payments together, bill first, and the group
 * with the newest entry on top.
 */
class DaybookGroupingTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Shop::create(['name' => 'Test Shop', 'address' => 'x', 'phone' => '1234567890']);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
    }

    private function sale(string $name, string $no, float $total): SaleInvoice
    {
        $c = Customer::create(['name' => $name, 'phone' => (string) random_int(6000000000, 9999999999)]);
        $e = Entity::firstOrCreate(['name' => $name], ['type' => 'CUSTOMER', 'opening_balance' => 0]);
        return SaleInvoice::create([
            'invoice_no' => $no, 'shop_id' => $this->shop->id, 'customer_id' => $c->id, 'user_id' => $this->owner->id,
            'sale_date' => now()->toDateString(), 'total_amount' => $total, 'grand_total' => $total, 'total_paid' => 0,
            'payment_method' => 'cash', 'bill_type' => 'kaccha', 'accounting_entity_id' => $e->id,
        ]);
    }

    private function pay(SaleInvoice $s, float $amount, ?string $party = null): void
    {
        $e = Entity::firstOrCreate(['name' => $party ?? $s->customer->name], ['type' => 'CUSTOMER', 'opening_balance' => 0]);
        Transaction::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'transaction_date' => now()->toDateString(),
            'amount' => $amount, 'type' => 'IN', 'payment_mode' => 'CASH', 'category' => 'SALE', 'description' => 'paid',
            'accounting_entity_id' => $e->id, 'entity_name' => $e->name,
            'entity_type' => SaleInvoice::class, 'entity_id' => $s->id,
        ]);
    }

    public function test_bill_and_its_payments_sit_together_newest_group_first()
    {
        $urwashi = $this->sale('URWASHI SAHU', 'SAL-A', 34999);
        $deepak = $this->sale('DEEPAK YADAV', 'SAL-B', 28000);
        $this->pay($deepak, 6000);
        Entity::create(['name' => 'LAXMI MOBILE', 'type' => 'SHOP_CUSTOMER', 'opening_balance' => 0]);
        Transaction::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'transaction_date' => now()->toDateString(),
            'amount' => 10000, 'type' => 'IN', 'payment_mode' => 'CASH', 'category' => 'ENTITY_SETTLEMENT',
            'description' => 'Manual settlement', 'accounting_entity_id' => Entity::where('name', 'LAXMI MOBILE')->value('id'),
            'entity_name' => 'LAXMI MOBILE', 'entity_type' => Entity::class, 'entity_id' => Entity::where('name', 'LAXMI MOBILE')->value('id'),
        ]);
        $this->pay($deepak, 20711, 'BAJAJ FIN');
        $this->pay($urwashi, 25000); // newest: URWASHI's group goes on top

        $rows = collect($this->actingAs($this->owner)->getJson('/api/ledgers/daybook?' . http_build_query([
            'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
        ]))->assertOk()->json('entries'));

        $this->assertSame(
            ['URWASHI SAHU:SALE', 'URWASHI SAHU:RECEIPT', 'DEEPAK YADAV:SALE', 'DEEPAK YADAV:RECEIPT', 'BAJAJ FIN:RECEIPT', 'LAXMI MOBILE:RECEIPT'],
            $rows->map(fn($r) => $r['entity']['name'] . ':' . $r['voucher_type'])->all()
        );
        $this->assertTrue($rows[0]['group_start']);
        $this->assertFalse($rows[1]['group_start']);
        $this->assertSame(3, $rows[2]['group_size']);
        $this->assertSame(1, $rows[5]['group_size']);
    }
}
