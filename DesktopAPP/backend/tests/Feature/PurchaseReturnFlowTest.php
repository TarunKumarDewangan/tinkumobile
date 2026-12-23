<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Entity;
use App\Models\Inventory;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseItem;
use App\Models\PurchaseReturn;
use App\Models\SaleInvoice;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\StockAdjustment;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Sending purchased goods back to the supplier: full or partial, IMEI units
 * or plain quantities, at the bought rate or a new one, adjusted in the
 * supplier's account or refunded — and cancelling it again.
 */
class PurchaseReturnFlowTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $owner;
    private Supplier $supplier;
    private Entity $supplierEntity;
    private Category $mobile;
    private Category $accessory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Shop::create(['name' => 'Test Shop', 'address' => 'x', 'phone' => '1234567890']);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        $this->supplier = Supplier::create(['name' => 'VIJAY MARKETING', 'phone' => '9000000003', 'address' => 'Raipur']);
        $this->supplierEntity = Entity::where('name', 'VIJAY MARKETING')->first()
            ?? Entity::create(['name' => 'VIJAY MARKETING', 'type' => 'SUPPLIER', 'opening_balance' => 0, 'balance_type' => 'PAYABLE',
                'relation_type' => Supplier::class, 'relation_id' => $this->supplier->id]);
        $this->mobile = Category::create(['name' => 'Mobile New', 'slug' => 'MOBILE-NEW']);
        $this->accessory = Category::create(['name' => 'Accessories', 'slug' => 'accessories']);
        Cache::forget('category_mobile_new_id');
    }

    private function pin(): array
    {
        $t = 'pin-' . uniqid();
        Cache::put("pin_token:{$t}", $this->owner->id, 60);
        return ['X-Pin-Token' => $t];
    }

    /** A received bill with one line; stock added as markReceived would. */
    private function purchase(Product $product, int $qty, float $rate, ?string $imeis = null, string $status = 'received', int $damaged = 0): array
    {
        $invoice = PurchaseInvoice::create([
            'invoice_no' => 'PUR-' . uniqid(), 'shop_id' => $this->shop->id, 'supplier_id' => $this->supplier->id,
            'user_id' => $this->owner->id, 'purchase_date' => now()->subDay()->toDateString(), 'status' => $status,
            'total_amount' => $qty * $rate, 'grand_total' => $qty * $rate, 'calculate_gst' => false,
            'accounting_entity_id' => $this->supplierEntity->id,
        ]);
        $item = PurchaseItem::create([
            'purchase_invoice_id' => $invoice->id, 'product_id' => $product->id, 'current_shop_id' => $this->shop->id,
            'imei' => $imeis, 'quantity' => $qty, 'received_quantity' => $status === 'received' ? $qty : 0,
            'damaged_quantity' => $damaged, 'unit_price' => $rate, 'total' => $qty * $rate,
        ]);
        if ($status === 'received') Inventory::addStock($this->shop->id, $product->id, $qty - $damaged);
        return [$invoice, $item];
    }

    private function phone(): Product
    {
        return Product::create(['name' => 'VIVO V80 5G', 'category_id' => $this->mobile->id, 'sku' => 'VIVO-' . uniqid(), 'purchase_price' => 25000, 'selling_price' => 29000]);
    }

    private function cover(): Product
    {
        return Product::create(['name' => 'BACK COVER', 'category_id' => $this->accessory->id, 'sku' => 'CVR-' . uniqid(), 'purchase_price' => 100, 'selling_price' => 250]);
    }

    private function stock(Product $p): int
    {
        return (int) Inventory::where('shop_id', $this->shop->id)->where('product_id', $p->id)->value('stock');
    }

    private function supplierBalance(): float
    {
        return (float) $this->actingAs($this->owner)->getJson("/api/ledgers/statement/{$this->supplierEntity->id}")->assertOk()->json('closing_balance');
    }

    private function returnIt(PurchaseInvoice $invoice, array $lines, array $extra = [])
    {
        return $this->actingAs($this->owner)->withHeaders($this->pin())
            ->postJson("/api/purchase-invoices/{$invoice->id}/returns", $extra + ['return_date' => now()->toDateString(), 'lines' => $lines]);
    }

    public function test_returning_one_imei_unit_at_the_bought_rate()
    {
        $phone = $this->phone();
        [$invoice, $item] = $this->purchase($phone, 3, 25000, 'IMEI111,IMEI222,IMEI333');
        $before = $this->supplierBalance(); // we owe 75,000

        $list = $this->actingAs($this->owner)->getJson("/api/purchase-invoices/{$invoice->id}/returnable")->assertOk()->json('lines.0');
        $this->assertSame(['IMEI111', 'IMEI222', 'IMEI333'], $list['imeis']);
        $this->assertEquals(25000, $list['purchase_rate']);

        $this->returnIt($invoice, [['purchase_item_id' => $item->id, 'imeis' => ['IMEI222'], 'return_rate' => 25000]])->assertCreated();

        $item->refresh();
        $this->assertSame('IMEI111,IMEI333', $item->imei);
        $this->assertSame(2, (int) $item->received_quantity);
        $this->assertSame(3, (int) $item->quantity); // the bill stays as bought
        $this->assertSame(2, $this->stock($phone));

        $row = Ledger::where('voucher_type', 'PURCHASE_RETURN')->first();
        $this->assertEquals(25000, $row->debit);
        $this->assertStringContainsString('against #' . $invoice->invoice_no, $row->particulars);
        $this->assertStringContainsString('1× VIVO V80 5G @ ₹25,000', $row->particulars);
        $this->assertEqualsWithDelta($before + 25000, $this->supplierBalance(), 0.01); // owe 25,000 less

        // The returned unit is gone from the stock list the sale screen uses.
        $imeis = collect($this->actingAs($this->owner)->getJson('/api/products?group_by_config=false')->assertOk()->json())
            ->pluck('attributes.imei')->filter()->values()->all();
        $this->assertEqualsCanonicalizing(['IMEI111', 'IMEI333'], $imeis);

        $this->assertSame(1, StockAdjustment::where('reason', 'purchase_return')->where('type', 'remove')->count());
        $this->assertSame(1, (int) $this->actingAs($this->owner)->getJson('/api/purchase-invoices')->json('data.0.items.0.returned_quantity'));
    }

    public function test_a_sold_unit_cannot_be_returned()
    {
        $phone = $this->phone();
        [$invoice, $item] = $this->purchase($phone, 2, 25000, 'IMEI111,IMEI222');
        $sale = SaleInvoice::create([
            'invoice_no' => 'SAL-1', 'shop_id' => $this->shop->id, 'customer_id' => \App\Models\Customer::create(['name' => 'RAHUL', 'phone' => '9000000009'])->id, 'user_id' => $this->owner->id, 'sale_date' => now()->toDateString(),
            'total_amount' => 29000, 'grand_total' => 29000, 'total_paid' => 29000, 'payment_method' => 'cash', 'bill_type' => 'pakka',
        ]);
        SaleItem::create(['sale_invoice_id' => $sale->id, 'product_id' => $phone->id, 'imei' => 'IMEI111', 'quantity' => 1, 'unit_price' => 29000, 'total' => 29000]);

        $list = $this->actingAs($this->owner)->getJson("/api/purchase-invoices/{$invoice->id}/returnable")->json('lines.0');
        $this->assertSame(['IMEI222'], $list['imeis']);
        $this->assertSame(['IMEI111'], $list['sold_imeis']);

        $this->returnIt($invoice, [['purchase_item_id' => $item->id, 'imeis' => ['IMEI111'], 'return_rate' => 25000]])
            ->assertStatus(422)->assertJsonFragment(['message' => 'IMEI IMEI111 (VIVO V80 5G) can\'t be returned — it is already sold.']);
        $this->assertSame(0, PurchaseReturn::count());
    }

    public function test_partial_quantity_at_a_new_rate_with_cash_refund_and_report()
    {
        $cover = $this->cover();
        [$invoice, $item] = $this->purchase($cover, 10, 100);

        $this->returnIt($invoice, [['purchase_item_id' => $item->id, 'quantity' => 4, 'return_rate' => 80]],
            ['refund_amount' => 200, 'refund_mode' => 'CASH', 'notes' => 'colour wrong'])->assertCreated();

        $this->assertSame(6, $this->stock($cover));
        $this->assertSame(6, (int) $item->fresh()->received_quantity);

        $ret = PurchaseReturn::first();
        $this->assertEquals(320, $ret->total_amount);
        $this->assertEquals(400, $ret->purchase_value);
        $this->assertStringContainsString('4× BACK COVER @ ₹80 (bought @ ₹100)', Ledger::where('voucher_type', 'PURCHASE_RETURN')->value('particulars'));

        $refund = Transaction::where('entity_type', PurchaseReturn::class)->first();
        $this->assertSame('IN', $refund->type);
        $this->assertEquals(200, $refund->amount);
        $this->assertEquals(200, Ledger::where('voucher_type', 'RECEIPT')->where('entity_id', $this->supplierEntity->id)->value('credit'));
        // owe 1,000 − 320 return + 200 refund received = 880
        $this->assertEqualsWithDelta(-880, $this->supplierBalance(), 0.01);

        $report = $this->actingAs($this->owner)->getJson('/api/purchase-returns?group_by=month')->assertOk()->json();
        $this->assertSame(1, $report['totals']['count']);
        $this->assertEquals(4, $report['totals']['units']);
        $this->assertEquals(80, $report['totals']['rate_loss']);
        $this->assertEquals(200, $report['totals']['refund_amount']);
        $this->assertEquals(120, $report['totals']['adjusted']);
        $this->assertSame(now()->format('Y-m'), $report['periods'][0]['period']);

        // Daybook: the return row says how it was settled — cash back, rest adjusted.
        $day = collect($this->actingAs($this->owner)->getJson('/api/ledgers/daybook?' . http_build_query([
            'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
        ]))->assertOk()->json('entries'));
        $row = $day->first(fn($r) => $r['voucher_type'] === 'PURCHASE_RETURN');
        $this->assertEqualsCanonicalizing([['mode' => 'CASH', 'amount' => 200], ['mode' => 'ADJUSTED', 'amount' => 120]], $row['payment_modes']);

        // Can't send back more than is left.
        $this->returnIt($invoice, [['purchase_item_id' => $item->id, 'quantity' => 7, 'return_rate' => 100]])->assertStatus(422);
    }

    public function test_cancelling_puts_everything_back()
    {
        $phone = $this->phone();
        [$invoice, $item] = $this->purchase($phone, 2, 25000, 'IMEI111,IMEI222');
        Entity::create(['name' => 'HARISH QR CODE', 'type' => 'UPI', 'opening_balance' => 0]);
        $before = $this->supplierBalance();

        $this->returnIt($invoice, [['purchase_item_id' => $item->id, 'imeis' => ['IMEI111', 'IMEI222'], 'return_rate' => 25000]],
            ['refund_amount' => 50000, 'refund_mode' => 'HARISH QR CODE'])->assertCreated();
        $this->assertSame(0, $this->stock($phone));
        $this->assertSame(2, Transaction::count()); // refund + its bank copy

        // The bill can't be edited or deleted while the return stands.
        $this->actingAs($this->owner)->deleteJson("/api/purchase-invoices/{$invoice->id}")->assertStatus(422);

        $ret = PurchaseReturn::first();
        $this->actingAs($this->owner)->postJson("/api/purchase-returns/{$ret->id}/cancel")->assertStatus(403); // PIN needed
        $this->actingAs($this->owner)->withHeaders($this->pin())->postJson("/api/purchase-returns/{$ret->id}/cancel")->assertOk();

        $item->refresh();
        $this->assertEqualsCanonicalizing(['IMEI111', 'IMEI222'], explode(',', $item->imei));
        $this->assertSame(2, (int) $item->received_quantity);
        $this->assertSame(2, $this->stock($phone));
        $this->assertSame(0, Ledger::where('voucher_type', 'PURCHASE_RETURN')->count());
        $this->assertSame(0, Transaction::count()); // refund and bank copy both gone
        $this->assertSame(0, StockAdjustment::count());
        $this->assertEqualsWithDelta($before, $this->supplierBalance(), 0.01);
        $this->assertTrue($ret->fresh()->is_cancelled);

        $this->actingAs($this->owner)->deleteJson("/api/purchase-invoices/{$invoice->id}")->assertOk();
        $this->assertSame(0, PurchaseReturn::count());
    }

    public function test_damaged_units_go_back_without_touching_stock()
    {
        $cover = $this->cover();
        [$invoice, $item] = $this->purchase($cover, 10, 100, null, 'received', 3); // 7 good in stock

        $this->returnIt($invoice, [['purchase_item_id' => $item->id, 'quantity' => 3, 'is_damaged' => true, 'return_rate' => 100]])->assertCreated();

        $this->assertSame(7, $this->stock($cover));
        $item->refresh();
        $this->assertSame(0, (int) $item->damaged_quantity);
        $this->assertSame(7, (int) $item->received_quantity);
        $this->returnIt($invoice, [['purchase_item_id' => $item->id, 'quantity' => 1, 'is_damaged' => true, 'return_rate' => 100]])->assertStatus(422);
    }

    public function test_an_ordered_bill_has_nothing_to_return()
    {
        [$invoice, $item] = $this->purchase($this->cover(), 5, 100, null, 'ordered');
        $this->returnIt($invoice, [['purchase_item_id' => $item->id, 'quantity' => 1, 'return_rate' => 100]])
            ->assertStatus(422)->assertJsonFragment(['message' => 'This purchase is still ORDERED — nothing was added to stock, so there is nothing to return. Receive it first.']);
    }
}
