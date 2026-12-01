<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseItem;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Purchase cost is shown both ex-GST (the line's rate) and incl. GST (rate +
 * its share of the bill's GST) on Stocks, Products and Purchase Details.
 */
class PurchaseCostInclGstTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private PurchaseInvoice $bill;
    private Product $phone;

    protected function setUp(): void
    {
        parent::setUp();
        $shop = Shop::create(['name' => 'Main', 'address' => 'x', 'phone' => '1234567890', 'is_main' => true]);
        $this->owner = User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]);
        $cat = Category::create(['name' => 'Mobile New', 'slug' => 'mobile-new']);
        $this->phone = Product::create(['name' => 'VIVO V70', 'sku' => 'V70', 'selling_price' => 14999, 'purchase_price' => 10000, 'category_id' => $cat->id, 'condition' => 'new']);
        $supplier = Supplier::create(['name' => 'DIST', 'phone' => '9000000000', 'address' => 'x']);
        // 18% GST on a 10,000 + 10,000 bill
        $this->bill = PurchaseInvoice::create([
            'invoice_no' => 'PUR-G1', 'shop_id' => $shop->id, 'supplier_id' => $supplier->id, 'user_id' => $this->owner->id,
            'purchase_date' => now()->toDateString(), 'status' => 'received', 'calculate_gst' => true,
            'total_amount' => 20000, 'cgst_amount' => 1800, 'sgst_amount' => 1800, 'grand_total' => 23600,
        ]);
        PurchaseItem::create([
            'purchase_invoice_id' => $this->bill->id, 'product_id' => $this->phone->id, 'imei' => '111111111111111,222222222222222',
            'ram' => '8', 'storage' => '256', 'color' => 'RED',
            'quantity' => 2, 'received_quantity' => 2, 'unit_price' => 10000, 'selling_price' => 14999, 'total' => 20000,
        ]);
    }

    public function test_stock_list_has_both_prices()
    {
        $rows = collect($this->actingAs($this->owner)->getJson('/api/products?group_by_config=false')->assertOk()->json());
        $row = $rows->first(fn($r) => ($r['attributes']['imei'] ?? null) === '111111111111111');
        $this->assertEquals(10000, (float) $row['purchase_price']);
        $this->assertEquals(11800, (float) $row['purchase_price_incl_gst']);

        $group = collect($this->actingAs($this->owner)->getJson('/api/products?group_by_config=true')->assertOk()->json())->first();
        $this->assertEquals(11800, (float) $group['purchase_price_incl_gst_max']);
    }

    public function test_products_list_and_purchase_details_have_incl_gst()
    {
        $p = collect($this->actingAs($this->owner)->getJson('/api/products')->assertOk()->json())->firstWhere('id', $this->phone->id);
        $this->assertEquals(11800, (float) $p['purchase_price_incl_gst']);

        $res = $this->actingAs($this->owner)->getJson("/api/purchase-invoices/{$this->bill->id}")->assertOk();
        $item = $res->json('data.items.0') ?? $res->json('items.0');
        $this->assertEquals(11800, (float) $item['cost_incl_gst']);
    }
}
