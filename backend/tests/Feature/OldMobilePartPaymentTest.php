<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\Shop;
use App\Models\Customer;
use App\Models\Entity;
use App\Models\Transaction;
use App\Models\OldMobilePurchase;

/**
 * 2nd hand purchase on Pay Later with part of the price paid on the spot:
 * only that part leaves the till, the rest stays owed to the seller.
 */
class OldMobilePartPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $user;
    private Customer $customer;
    private Entity $entity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Shop::create(['name' => 'Test Shop', 'address' => 'x', 'phone' => '1234567890']);
        $this->user = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        $this->customer = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Ramesh Seller', 'phone' => '9999900001']);
        \App\Models\Category::create(['name' => 'Mobile Old', 'slug' => 'mobile-old']);
        $this->entity = Entity::where('relation_type', Customer::class)->where('relation_id', $this->customer->id)->firstOrFail();
    }

    /** What the shop still owes the seller on their ledger (payable in, minus paid out). */
    private function stillOwed(): float
    {
        $rows = Transaction::where('accounting_entity_id', $this->entity->id)
            ->where(fn ($q) => $q->whereNull('is_internal_transfer')->orWhere('is_internal_transfer', false));
        return (float) (clone $rows)->where('type', 'IN')->sum('amount') - (float) (clone $rows)->where('type', 'OUT')->sum('amount');
    }

    private function paidOut(int $purchaseId): float
    {
        return (float) Transaction::where('entity_type', OldMobilePurchase::class)->where('entity_id', $purchaseId)
            ->where('category', 'OLD_MOBILE_PURCHASE_PAYMENT')
            ->where(fn ($q) => $q->whereNull('is_internal_transfer')->orWhere('is_internal_transfer', false))
            ->sum('amount');
    }

    private function single(array $extra = [])
    {
        return $this->actingAs($this->user)->postJson('/api/old-mobiles', array_merge([
            'customer_id' => $this->customer->id, 'model_name' => 'Vivo Y20', 'purchase_price' => 10000,
            'purchase_date' => now()->toDateString(), 'shop_id' => $this->shop->id,
        ], $extra));
    }

    public function test_pay_later_with_part_paid_now_pays_only_that_part()
    {
        $res = $this->single(['pay_later' => true, 'paid_now_amount' => 4000, 'payment_mode' => 'CASH']);
        $res->assertStatus(201);
        $id = $res->json('id');

        $this->assertEquals(4000, (float) OldMobilePurchase::find($id)->paid_now_amount);
        $this->assertEquals(4000, $this->paidOut($id));
        // the shop still owes the seller the other 6,000
        $this->assertEquals(6000, $this->stillOwed());
    }

    public function test_plain_pay_later_still_pays_nothing_now()
    {
        $id = $this->single(['pay_later' => true])->assertStatus(201)->json('id');
        $this->assertEquals(0, $this->paidOut($id));
        $this->assertNull(OldMobilePurchase::find($id)->paid_now_amount);
        $this->assertEquals(10000, $this->stillOwed());
    }

    public function test_paid_now_must_be_less_than_the_total()
    {
        $this->single(['pay_later' => true, 'paid_now_amount' => 10000])->assertStatus(422);
        $this->assertEquals(0, OldMobilePurchase::count());
    }

    public function test_paid_now_is_ignored_when_not_pay_later()
    {
        $id = $this->single(['paid_now_amount' => 3000])->assertStatus(201)->json('id');
        $this->assertNull(OldMobilePurchase::find($id)->paid_now_amount);
        $this->assertEquals(10000, $this->paidOut($id));
        $this->assertEquals(0, $this->stillOwed());
    }

    public function test_bulk_spreads_paid_now_over_devices_in_order()
    {
        $res = $this->actingAs($this->user)->postJson('/api/old-mobiles/bulk', [
            'customer_id' => $this->customer->id, 'purchase_date' => now()->toDateString(), 'shop_id' => $this->shop->id,
            'pay_later' => true, 'paid_now_amount' => 7000, 'payment_mode' => 'CASH',
            'items' => [
                ['model_name' => 'Phone A', 'purchase_price' => 5000],
                ['model_name' => 'Phone B', 'purchase_price' => 5000],
            ],
        ]);
        $res->assertStatus(201);
        [$a, $b] = [$res->json('0.id'), $res->json('1.id')];

        $this->assertEquals(5000, $this->paidOut($a));
        $this->assertEquals(2000, $this->paidOut($b));
        $this->assertEquals(3000, $this->stillOwed());
    }

    public function test_edit_can_change_the_part_paid_now()
    {
        $id = $this->single(['pay_later' => true, 'paid_now_amount' => 4000])->json('id');

        $this->actingAs($this->user)->putJson("/api/old-mobiles/{$id}", [
            'customer_id' => $this->customer->id, 'model_name' => 'Vivo Y20', 'purchase_price' => 10000,
            'purchase_date' => now()->toDateString(), 'pay_later' => true, 'paid_now_amount' => 2500,
        ])->assertStatus(200);

        $this->assertEquals(2500, $this->paidOut($id));
        $this->assertEquals(7500, $this->stillOwed());

        // switching Pay Later off pays it all and clears the part amount
        $this->actingAs($this->user)->putJson("/api/old-mobiles/{$id}", [
            'customer_id' => $this->customer->id, 'model_name' => 'Vivo Y20', 'purchase_price' => 10000,
            'purchase_date' => now()->toDateString(), 'pay_later' => false, 'paid_now_amount' => 2500,
        ])->assertStatus(200);
        $this->assertNull(OldMobilePurchase::find($id)->paid_now_amount);
        $this->assertEquals(10000, $this->paidOut($id));
        $this->assertEquals(0, $this->stillOwed());
    }
}
