<?php

namespace Tests\Feature;

use App\Models\{Category, Customer, Entity, Inventory, OldMobilePurchase, Product, SaleInvoice, Shop, Transaction, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Entity Ledger's simple view: an exchange shows as one 2nd hand purchase row
 * and the closing balance is the same as with every entry shown.
 */
class LedgerSimpleExchangeTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $user;
    private Customer $customer;
    private Product $phone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Shop::create(['name' => 'S', 'address' => 'x', 'phone' => '1234567890']);
        $this->user = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        Category::create(['name' => 'Mobile Old', 'slug' => 'mobile-old']);
        $new = Category::create(['name' => 'Mobile New', 'slug' => 'mobile-new']);
        $this->customer = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Aman Test', 'phone' => '9999900001']);
        $this->phone = Product::create(['name' => 'V80', 'sku' => 'V80', 'selling_price' => 10000, 'purchase_price' => 8000, 'category_id' => $new->id]);
        Inventory::create(['shop_id' => $this->shop->id, 'product_id' => $this->phone->id, 'stock' => 5]);
        $this->actingAs($this->user);
    }

    private function buyOld(float $price = 3000, array $extra = []): int
    {
        return $this->postJson('/api/old-mobiles', $extra + [
            'customer_id' => $this->customer->id, 'model_name' => 'One Plus 7 Pro', 'purchase_date' => now()->toDateString(),
            'shop_id' => $this->shop->id, 'purchase_price' => $price, 'is_exchange' => true, 'exchange_credit_mode' => 'reserve',
        ])->assertStatus(201)->json('id');
    }

    /** ₹10,000 bill, part paid with exchange credit, ₹1,000 left due. Returns its number. */
    private function sell(float $exchange, ?string $date = null): string
    {
        $id = $this->postJson('/api/sale-invoices', [
            'sale_date' => $date ?? now()->toDateString(), 'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'customer_name' => $this->customer->name,
            'payment_method' => 'cash', 'bill_type' => 'pakka', 'calculate_gst' => false,
            'items' => [['product_id' => $this->phone->id, 'quantity' => 1, 'unit_price' => 10000, 'subtotal' => 10000]],
            'subtotal' => 10000, 'discount' => 0, 'total' => 10000, 'total_paid' => 9000 - $exchange, 'exchange_paid' => $exchange,
        ])->assertStatus(201)->json('id');
        return SaleInvoice::find($id)->invoice_no;
    }

    private function statement(array $params = []): array
    {
        $entityId = Entity::where('relation_type', Customer::class)->where('relation_id', $this->customer->id)->value('id');
        return $this->getJson("/api/ledgers/statement/{$entityId}?" . http_build_query($params))->assertOk()->json();
    }

    /** Simple view, after checking it agrees with the full one and with itself. */
    private function simple(array $params = []): \Illuminate\Support\Collection
    {
        $full = $this->statement($params);
        $simple = $this->statement($params + ['simple' => 1]);
        $this->assertEqualsWithDelta($full['closing_balance'], $simple['closing_balance'], 0.001);
        $rows = collect($simple['entries']);
        $this->assertEqualsWithDelta($simple['closing_balance'], $simple['opening_balance'] + $rows->sum('debit') - $rows->sum('credit'), 0.001);
        if ($rows->isNotEmpty()) $this->assertEqualsWithDelta($simple['closing_balance'], $rows->last()['running_balance'], 0.001);
        return $rows;
    }

    private function ofType($rows, string $type) { return $rows->where('display_type', $type)->values(); }

    public function test_used_exchange_is_one_row_naming_the_bill()
    {
        $this->buyOld();
        $no = $this->sell(3000);

        $rows = $this->simple();
        $purchase = $this->ofType($rows, 'OLD_MOBILE_PURCHASE');
        $this->assertCount(1, $purchase);
        $this->assertEquals(3000, $purchase[0]['credit']);
        $this->assertStringStartsWith('Old mobile purchase: One Plus 7 Pro', $purchase[0]['particulars']);
        $this->assertStringContainsString("₹3,000 credit used in Invoice #{$no}", $purchase[0]['particulars']);
        $this->assertCount(0, $this->ofType($rows, 'EXCHANGE_CREDIT_GIVEN'));
        $this->assertCount(0, $this->ofType($rows, 'EXCHANGE_CREDIT_USED'));

        // Without the flag nothing changes, and nothing was saved by folding.
        $full = collect($this->statement()['entries']);
        $this->assertCount(1, $this->ofType($full, 'EXCHANGE_CREDIT_GIVEN'));
        $this->assertCount(1, $this->ofType($full, 'EXCHANGE_CREDIT_USED'));
    }

    public function test_cash_purchase_shows_purchase_and_cash_paid()
    {
        $this->buyOld(3000, ['is_exchange' => false, 'exchange_credit_mode' => null, 'payment_mode' => 'CASH']);
        $rows = $this->simple();
        $this->assertCount(2, $rows);
        $this->assertEquals([0, 3000], [$rows[0]['debit'], $rows[0]['credit']]);
        $this->assertEquals([3000, 0], [$rows[1]['debit'], $rows[1]['credit']]);
        $this->assertStringStartsWith('Cash Paid', $rows[1]['particulars']);
    }

    public function test_part_credit_part_cash()
    {
        $this->buyOld(3000, ['exchange_credit_amount' => 2000, 'payment_mode' => 'CASH']);
        $no = $this->sell(2000);
        $rows = $this->simple();
        $this->assertCount(0, $this->ofType($rows, 'EXCHANGE_CREDIT_GIVEN'));
        $this->assertStringContainsString("₹2,000 credit used in Invoice #{$no}", $this->ofType($rows, 'OLD_MOBILE_PURCHASE')[0]['particulars']);
        $this->assertTrue($rows->contains(fn ($r) => (float) $r['debit'] === 1000.0 && str_starts_with($r['particulars'], 'Cash Paid')));
    }

    public function test_unspent_credit_keeps_its_row()
    {
        $this->buyOld();
        $this->assertEquals(3000, $this->ofType($this->simple(), 'EXCHANGE_CREDIT_GIVEN')[0]['debit']);

        $this->sell(1000);
        $rows = $this->simple();
        $this->assertEquals(2000, $this->ofType($rows, 'EXCHANGE_CREDIT_GIVEN')[0]['debit']);
        $this->assertCount(0, $this->ofType($rows, 'EXCHANGE_CREDIT_USED'));
    }

    public function test_two_phones_used_on_one_bill()
    {
        $this->buyOld(3000);
        $this->buyOld(2000, ['model_name' => 'Redmi 9']);
        $this->sell(4000);
        $rows = $this->simple();
        $purchases = $this->ofType($rows, 'OLD_MOBILE_PURCHASE');
        $this->assertStringContainsString('₹3,000 credit used', $purchases[0]['particulars']);
        $this->assertStringContainsString('₹1,000 credit used', $purchases[1]['particulars']);
        $this->assertEquals(1000, $this->ofType($rows, 'EXCHANGE_CREDIT_GIVEN')->sum('debit'));
    }

    public function test_date_filter_that_hides_the_purchase_keeps_the_used_row()
    {
        $this->buyOld(3000, ['purchase_date' => now()->subDays(5)->toDateString()]);
        $this->sell(3000);
        $rows = $this->simple(['start_date' => now()->subDay()->toDateString()]);
        $this->assertEquals(3000, $this->ofType($rows, 'EXCHANGE_CREDIT_USED')[0]['credit']);
        // ...and one that hides the bill keeps the credit waiting in the wallet.
        $rows = $this->simple(['end_date' => now()->subDays(2)->toDateString()]);
        $this->assertEquals(3000, $this->ofType($rows, 'EXCHANGE_CREDIT_GIVEN')[0]['debit']);
    }

    public function test_adjust_mode_is_already_one_row()
    {
        $this->buyOld(3000, ['exchange_credit_mode' => 'adjust']);
        $rows = $this->simple();
        $this->assertCount(1, $rows);
        $this->assertEquals(3000, $rows[0]['credit']);
    }
}
