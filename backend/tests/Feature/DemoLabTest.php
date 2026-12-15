<?php

namespace Tests\Feature;

use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Demo Lab: purchases, sales, stock and books on demo_* tables only.
 */
class DemoLabTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $shop = Shop::create(['name' => 'Test Shop', 'address' => 'x', 'phone' => '1234567890']);
        $this->owner = User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]);
    }

    private function api()
    {
        return $this->actingAs($this->owner);
    }

    private function stockOf(string $name): int
    {
        return (int) collect($this->api()->getJson('/api/demo/stock')->assertOk()->json('rows'))->firstWhere('name', $name)['stock'];
    }

    public function test_staff_cannot_open_the_demo_lab()
    {
        $staff = User::factory()->create(['shop_id' => $this->owner->shop_id, 'is_owner' => false]);
        $this->actingAs($staff)->getJson('/api/demo/meta')->assertForbidden();
    }

    public function test_purchase_sale_exchange_and_books_add_up_without_touching_real_tables()
    {
        $realLedger = DB::table('ledgers')->count();
        $realProducts = DB::table('products')->count();

        $this->api()->postJson('/api/demo/sample')->assertOk();
        $this->assertSame(2, $this->stockOf('VIVO Y28 5G'));
        $this->assertSame(10, $this->stockOf('BOAT ROCKERZ 255 NECKBAND'));
        $this->assertSame(1, $this->stockOf('HP 15S FQ5111TU'));
        $this->assertSame(1, $this->stockOf('DELL INSPIRON 3511'));

        // supplier bill: rate after 3.85% + 2% discounts, 18% GST on top
        $bill = DB::table('demo_purchases')->where('bill_no', 'VM-1021')->first();
        $vivoRate = round(12500 * (1 - 0.0385) * (1 - 0.02), 2);
        $ex = round($vivoRate * 2, 2) + 6500 + 1250;
        $this->assertEqualsWithDelta(round($ex * 1.18), (float) $bill->grand_total, 0.01);

        // look up by IMEI → the piece
        $hit = $this->api()->getJson('/api/demo/lookup?q=861234500000011')->assertOk()->json();
        $unitId = $hit['unit']['id'];
        $vivo = $hit['product']['id'];
        $neck = $this->api()->getJson('/api/demo/lookup?q=8904130838372')->assertOk()->json('matches.0.id');

        $sale = $this->api()->postJson('/api/demo/sales', [
            'date' => now()->toDateString(), 'party' => ['name' => 'Urwashi Sahu', 'phone' => '9000000201'],
            'items' => [
                ['product_id' => $vivo, 'unit_id' => $unitId, 'qty' => 1, 'price' => 15999],
                ['product_id' => $neck, 'qty' => 2, 'price' => 999],
            ],
            'cash_discount' => 999, 'cash_discount_on_receipt' => false,
            'exchange' => [['category' => 'mobile_old', 'name' => 'Redmi Note 10', 'serial' => '868000000000001', 'value' => 3000]],
            'payments' => [['mode' => 'CASH', 'amount' => 10000], ['mode' => 'UPI', 'amount' => 2000]],
        ])->assertCreated()->json();

        $this->assertEquals(16998, $sale['sale']['grand_total']);
        $this->assertEquals(17997, $sale['sale']['receipt_total']);      // printed bill hides the cash discount
        $this->assertEquals(1998, $sale['sale']['balance']);              // 16998 − 3000 exchange − 12000 paid
        $this->assertSame(1, $this->stockOf('VIVO Y28 5G'));
        $this->assertSame(8, $this->stockOf('BOAT ROCKERZ 255 NECKBAND'));
        $this->assertSame(1, $this->stockOf('REDMI NOTE 10'));            // exchange came into 2nd hand stock

        // a sold piece can't be sold again
        $this->api()->getJson('/api/demo/lookup?q=861234500000011')->assertOk()->assertJsonPath('sold', true);
        $this->api()->postJson('/api/demo/sales', [
            'date' => now()->toDateString(), 'items' => [['product_id' => $vivo, 'unit_id' => $unitId, 'qty' => 1, 'price' => 15999]],
        ])->assertStatus(422);

        // books: one line per bill, the customer owes the balance
        $partyId = DB::table('demo_parties')->where('name', 'URWASHI SAHU')->value('id');
        $ledger = $this->api()->getJson("/api/demo/parties/{$partyId}/ledger")->assertOk()->json();
        $this->assertEquals(1998, $ledger['closing']);
        $saleRow = collect($ledger['entries'])->firstWhere('voucher_type', 'SALE');
        $this->assertEquals(16998, $saleRow['debit']);
        $this->assertStringContainsString('Cash discount ₹999', $saleRow['particulars']);
        $this->assertNull(collect($ledger['entries'])->firstWhere('voucher_type', 'SALE_DISCOUNT'));

        $day = $this->api()->getJson('/api/demo/daybook')->assertOk()->json();
        $this->assertSame('SALE', $day['entries'][0]['voucher_type']);    // newest group first, bill on top
        $this->assertEquals(12000, $day['money_in']);

        $this->api()->getJson('/api/demo/gst')->assertOk()->assertJsonStructure(['output_gst', 'input_gst', 'payable']);
        $this->api()->getJson('/api/demo/profit')->assertOk()->assertJsonStructure(['rows', 'by_category', 'totals']);

        // deleting the sale puts everything back
        $this->api()->deleteJson('/api/demo/sales/' . $sale['sale']['id'])->assertOk();
        $this->assertSame(2, $this->stockOf('VIVO Y28 5G'));
        $this->assertSame(10, $this->stockOf('BOAT ROCKERZ 255 NECKBAND'));
        $this->assertSame(0, $this->stockOf('REDMI NOTE 10'));

        // the real app saw none of it
        $this->assertSame($realLedger, DB::table('ledgers')->count());
        $this->assertSame($realProducts, DB::table('products')->count());

        $this->api()->postJson('/api/demo/reset')->assertOk();
        $this->assertSame(0, DB::table('demo_products')->count());
    }

    public function test_purchase_rules()
    {
        $base = ['date' => now()->toDateString(), 'party' => ['name' => 'X']];

        // second hand only takes old devices
        $this->api()->postJson('/api/demo/purchases', $base + ['mode' => 'second_hand', 'items' => [
            ['product' => ['category' => 'mobile_new', 'name' => 'A'], 'qty' => 1, 'list_rate' => 100, 'serials' => ['1']],
        ]])->assertStatus(422);

        // one serial per piece
        $this->api()->postJson('/api/demo/purchases', $base + ['mode' => 'bill', 'items' => [
            ['product' => ['category' => 'laptop_new', 'name' => 'L'], 'qty' => 2, 'list_rate' => 100, 'serials' => ['S1']],
        ]])->assertStatus(422);

        // a serial already in stock is refused
        $ok = $base + ['mode' => 'bill', 'items' => [
            ['product' => ['category' => 'laptop_new', 'name' => 'L'], 'qty' => 1, 'list_rate' => 100, 'serials' => ['S1']],
        ]];
        $this->api()->postJson('/api/demo/purchases', $ok)->assertCreated();
        $this->api()->postJson('/api/demo/purchases', $ok)->assertStatus(422);

        // second-hand purchase carries no GST
        $p = $this->api()->postJson('/api/demo/purchases', $base + ['mode' => 'second_hand', 'items' => [
            ['product' => ['category' => 'laptop_old', 'name' => 'OLD L'], 'qty' => 1, 'list_rate' => 9000, 'serials' => ['OL1']],
        ], 'payments' => [['mode' => 'CASH', 'amount' => 9000]]])->assertCreated()->json('purchase');
        $this->assertEquals(9000, $p['grand_total']);
        $this->assertEquals(0, $p['gst_total']);
    }

    public function test_real_supplier_and_product_are_suggested_and_copied_without_changing_them()
    {
        $catId = DB::table('categories')->insertGetId(['name' => 'Mobile New', 'slug' => 'mobile-new', 'created_at' => now(), 'updated_at' => now()]);
        $realProductId = DB::table('products')->insertGetId([
            'category_id' => $catId, 'sku' => 'RN70-8-128', 'name' => 'REALME NARZO 70', 'purchase_price' => 11000, 'selling_price' => 13499,
            'attributes' => json_encode(['ram' => '8', 'storage' => '128', 'color' => 'BLUE']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $realEntityId = DB::table('entities')->insertGetId([
            'name' => 'HP TELECOM RAIPUR', 'type' => 'SUPPLIER', 'phone' => '9000000001',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('entities')->insert(['name' => 'HDFC BANK', 'type' => 'BANK', 'created_at' => now(), 'updated_at' => now()]);
        $before = [DB::table('products')->count(), DB::table('entities')->count(), DB::table('ledgers')->count(),
            DB::table('products')->where('id', $realProductId)->value('updated_at')];

        $this->assertContains('HDFC BANK', $this->api()->getJson('/api/demo/meta')->json('payment_modes'));

        $party = collect($this->api()->getJson('/api/demo/parties?q=HP TEL')->json())->firstWhere('source', 'real');
        $this->assertSame($realEntityId, $party['real_id']);
        $product = collect($this->api()->getJson('/api/demo/products?q=NARZO&category=mobile_new')->json())->firstWhere('source', 'real');
        $this->assertSame($realProductId, $product['real_id']);
        $this->assertSame('8GB', $product['attributes']['ram']);

        $buy = fn($imei) => $this->api()->postJson('/api/demo/purchases', [
            'mode' => 'bill', 'date' => '2026-12-15', 'party' => ['real_id' => $realEntityId, 'name' => 'HP TELECOM RAIPUR'],
            'items' => [[
                'real_product_id' => $realProductId, 'qty' => 1, 'list_rate' => 11000, 'gst_rate' => 18,
                'product' => ['category' => 'mobile_new', 'name' => 'REALME NARZO 70', 'attributes' => $product['attributes']],
                'serials' => [$imei],
            ]],
            'payments' => [['mode' => 'HDFC BANK', 'amount' => 12980]],
        ])->assertCreated();
        $buy('861111111111111');
        $buy('861111111111112');

        // copied once into the demo, real tables untouched
        $this->assertSame(1, DB::table('demo_parties')->where('real_entity_id', $realEntityId)->count());
        $this->assertSame(1, DB::table('demo_products')->where('real_product_id', $realProductId)->count());
        $this->assertSame(2, $this->stockOf('REALME NARZO 70'));
        $this->assertSame($before, [DB::table('products')->count(), DB::table('entities')->count(), DB::table('ledgers')->count(),
            DB::table('products')->where('id', $realProductId)->value('updated_at')]);

        // once copied, the suggestion lists the demo copy, not the real record again
        $list = collect($this->api()->getJson('/api/demo/parties?q=HP TEL')->json());
        $this->assertSame(['demo'], $list->pluck('source')->unique()->values()->all());
    }
}
