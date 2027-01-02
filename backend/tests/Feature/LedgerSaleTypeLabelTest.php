<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\Shop;
use App\Models\Product;
use App\Models\Inventory;
use App\Models\Customer;
use App\Models\Category;
use App\Models\Entity;

/**
 * Ledger "Type" column says what kind of phone a sale was: NEW_MOBILE_SALE,
 * OLD_MOBILE_SALE (2nd hand), both, or plain SALE for non-phone bills.
 */
class LedgerSaleTypeLabelTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    public function test_sale_rows_are_labelled_by_phone_type()
    {
        $shop = Shop::create(['name' => 'Test Shop', 'address' => 'x', 'phone' => '1234567890']);
        $user = User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]);
        $cats = [
            'new' => Category::create(['name' => 'Mobile New', 'slug' => 'mobile-new']),
            'old' => Category::create(['name' => 'Mobile Old', 'slug' => 'mobile-old']),
            'acc' => Category::create(['name' => 'Accessory', 'slug' => 'accessory']),
        ];
        $product = function (string $key) use ($cats, $shop) {
            $p = Product::create([
                'name' => strtoupper($key) . ' ITEM ' . (++$this->seq), 'sku' => 'SKU-' . $this->seq,
                'selling_price' => 1000, 'purchase_price' => 500, 'category_id' => $cats[$key]->id,
            ]);
            Inventory::create(['shop_id' => $shop->id, 'product_id' => $p->id, 'stock' => 5]);
            return $p;
        };
        $customer = Customer::create(['shop_id' => $shop->id, 'name' => 'Label Cust', 'phone' => '9999911111']);

        $sell = function (array $keys) use ($user, $shop, $customer, $product) {
            $items = array_map(fn ($k) => [
                'product_id' => $product($k)->id, 'quantity' => 1, 'unit_price' => 1000, 'subtotal' => 1000,
            ], $keys);
            $total = 1000 * count($keys);
            return $this->actingAs($user)->postJson('/api/sale-invoices', [
                'sale_date' => now()->toDateString(), 'shop_id' => $shop->id,
                'customer_id' => $customer->id, 'customer_name' => $customer->name,
                'payment_method' => 'cash', 'bill_type' => 'kaccha', 'calculate_gst' => false,
                'items' => $items, 'subtotal' => $total, 'discount' => 0, 'total' => $total, 'total_paid' => $total,
            ])->assertStatus(201)->json('invoice_no') ?? null;
        };

        $sell(['new']);
        $sell(['old']);
        $sell(['new', 'old']);
        $sell(['acc']);

        $entity = Entity::where('relation_type', Customer::class)->where('relation_id', $customer->id)->firstOrFail();
        $types = collect($this->actingAs($user)->getJson("/api/ledgers/statement/{$entity->id}")->assertOk()->json('entries'))
            ->where('voucher_type', 'SALE')
            ->map(fn ($r) => $r['display_type'] ?? 'SALE')
            ->sort()->values()->all();

        $this->assertEquals(['NEW_AND_OLD_MOBILE_SALE', 'NEW_MOBILE_SALE', 'OLD_MOBILE_SALE', 'SALE'], $types);
    }
}
