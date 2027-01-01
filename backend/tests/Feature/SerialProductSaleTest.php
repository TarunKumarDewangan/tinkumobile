<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\Shop;
use App\Models\Product;
use App\Models\Inventory;
use App\Models\Customer;
use App\Models\Supplier;
use App\Models\Category;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseItem;

/**
 * Non-mobile products bought with serial numbers (OTHER row ticked "has serial",
 * or a LAPTOP row) sell one serial at a time: a serial can't be sold twice,
 * must belong to the product, and staff must give one. Products without any
 * serials on record (older stock, plain accessories) sell as before.
 */
class SerialProductSaleTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $user;
    private Supplier $supplier;
    private Category $accessory;
    private Category $laptop;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Shop::create(['name' => 'Test Shop', 'address' => 'x', 'phone' => '1234567890']);
        $this->user = User::factory()->create(['shop_id' => $this->shop->id]); // staff, rules enforced
        Category::create(['name' => 'Mobile New', 'slug' => 'mobile-new']);
        $this->accessory = Category::create(['name' => 'Accessory', 'slug' => 'accessory']);
        $this->laptop = Category::whereRaw('LOWER(slug) = ?', ['laptop'])->first(); // added by the ensure_laptop_category migration
        $this->supplier = Supplier::create(['name' => 'Supplier', 'phone' => '0987654321', 'address' => 'x']);
    }

    private function product(string $name, Category $cat, array $attrs = []): Product
    {
        $p = Product::create([
            'name' => $name, 'sku' => 'SKU-' . (++$this->seq), 'selling_price' => 1500,
            'purchase_price' => 1000, 'category_id' => $cat->id, 'attributes' => $attrs,
        ]);
        Inventory::create(['shop_id' => $this->shop->id, 'product_id' => $p->id, 'stock' => 5]);
        return $p;
    }

    private function buy(Product $p, ?string $serials, int $qty): void
    {
        $inv = PurchaseInvoice::create([
            'invoice_no' => 'PUR-S-' . (++$this->seq), 'shop_id' => $this->shop->id,
            'supplier_id' => $this->supplier->id, 'user_id' => $this->user->id,
            'purchase_date' => now()->toDateString(), 'total_amount' => 1000 * $qty, 'grand_total' => 1000 * $qty,
            'status' => 'received',
        ]);
        PurchaseItem::create([
            'purchase_invoice_id' => $inv->id, 'product_id' => $p->id, 'imei' => $serials,
            'quantity' => $qty, 'received_quantity' => $qty, 'unit_price' => 1000, 'total' => 1000 * $qty,
        ]);
    }

    private function sell(Product $p, ?string $serial)
    {
        $customer = Customer::create(['name' => 'Cust ' . (++$this->seq), 'phone' => (string) random_int(7000000000, 7999999999)]);
        return $this->actingAs($this->user)->postJson('/api/sale-invoices', [
            'sale_date' => now()->toDateString(), 'shop_id' => $this->shop->id,
            'customer_id' => $customer->id, 'customer_name' => $customer->name,
            'payment_method' => 'cash', 'bill_type' => 'kaccha', 'calculate_gst' => false,
            'items' => [[
                'product_id' => $p->id, 'imei' => $serial,
                'quantity' => 1, 'unit_price' => 1500, 'subtotal' => 1500,
            ]],
            'subtotal' => 1500, 'discount' => 0, 'total' => 1500, 'total_paid' => 1500,
        ]);
    }

    public function test_serial_accessory_sells_each_serial_once()
    {
        $buds = $this->product('EARBUDS X', $this->accessory, ['has_serial' => true]);
        $this->buy($buds, 'EB001,EB002,EB003', 3);

        $this->sell($buds, 'EB002')->assertStatus(201);
        $this->sell($buds, 'EB002')->assertStatus(422)->assertJsonFragment(['message' => 'Serial No. EB002 has already been sold on invoice #' . \App\Models\SaleInvoice::latest('id')->value('invoice_no') . '.']);
        $this->sell($buds, 'EB003')->assertStatus(201);
    }

    public function test_serial_must_belong_to_the_product_and_is_required_for_staff()
    {
        $buds = $this->product('EARBUDS X', $this->accessory, ['has_serial' => true]);
        $this->buy($buds, 'EB001', 1);

        $this->sell($buds, 'TYPO99')->assertStatus(422);
        $this->sell($buds, null)->assertStatus(422)->assertJsonFragment(['message' => 'Serial No. is required for EARBUDS X. Please pick or scan the unit being sold.']);
    }

    public function test_laptop_serial_cannot_be_sold_twice()
    {
        $lap = $this->product('HP 15S', $this->laptop, ['processor' => 'I5']);
        $this->buy($lap, 'LAP001,LAP002', 2);

        $this->sell($lap, 'LAP001')->assertStatus(201);
        $this->sell($lap, 'LAP001')->assertStatus(422);
        $this->sell($lap, 'LAP002')->assertStatus(201);
    }

    public function test_products_without_serials_on_record_sell_as_before()
    {
        $cover = $this->product('BACK COVER', $this->accessory);
        $this->buy($cover, null, 5);
        $this->sell($cover, null)->assertStatus(201);

        // a laptop bought before serials were tracked
        $oldLap = $this->product('OLD LAPTOP', $this->laptop);
        $this->buy($oldLap, null, 1);
        $this->sell($oldLap, null)->assertStatus(201);
    }

    public function test_purchase_saves_serial_flag_and_processor_on_new_products()
    {
        $this->actingAs($this->user)->postJson('/api/purchase-invoices', [
            'supplier_id' => $this->supplier->id, 'shop_id' => $this->shop->id,
            'purchase_date' => now()->toDateString(), 'status' => 'received', 'bill_type' => 'kaccha',
            'items' => [
                ['product_id' => null, 'new_product_name' => 'BUDS NEW', 'category_id' => $this->accessory->id, 'has_serial' => true,
                 'imei' => 'BN1,BN2', 'quantity' => 2, 'unit_price' => 500],
                ['product_id' => null, 'new_product_name' => 'LAPPY 14', 'category_id' => $this->laptop->id, 'processor' => 'RYZEN 5',
                 'imei' => 'LP1', 'quantity' => 1, 'unit_price' => 40000],
            ],
        ])->assertStatus(201);

        $buds = Product::where('name', 'BUDS NEW')->first();
        $lappy = Product::where('name', 'LAPPY 14')->first();
        $this->assertTrue((bool) $buds->attributes['has_serial']);
        $this->assertSame('RYZEN 5', $lappy->attributes['processor']);
        $this->assertSame('BN1,BN2', PurchaseItem::where('product_id', $buds->id)->value('imei'));
    }
}
