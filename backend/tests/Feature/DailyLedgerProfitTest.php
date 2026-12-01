<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SaleInvoice;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Daily Ledger profit = sale price without GST − purchase price without GST
 * (it used to subtract the ex-GST purchase from the GST-inclusive sale).
 */
class DailyLedgerProfitTest extends TestCase
{
    use RefreshDatabase;

    public function test_profit_takes_the_gst_out_of_the_sale_price()
    {
        $shop = Shop::create(['name' => 'Main', 'address' => 'x', 'phone' => '1234567890', 'is_main' => true]);
        $owner = User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]);
        $cat = Category::create(['name' => 'Mobile New', 'slug' => 'mobile-new']);
        $phone = Product::create(['name' => 'IPHONE 15', 'sku' => 'IP15', 'selling_price' => 11800, 'purchase_price' => 9000, 'category_id' => $cat->id, 'condition' => 'new']);
        $kaccha = Product::create(['name' => 'Y11', 'sku' => 'Y11', 'selling_price' => 5000, 'purchase_price' => 4000, 'category_id' => $cat->id, 'condition' => 'new']);
        $customer = Customer::create(['name' => 'BUYER', 'phone' => '7000000000']);

        // GST bill: 11,800 incl. 18% → 10,000 without GST
        $gstBill = SaleInvoice::create([
            'invoice_no' => 'S-GST', 'shop_id' => $shop->id, 'customer_id' => $customer->id, 'user_id' => $owner->id,
            'sale_date' => now()->toDateString(), 'calculate_gst' => true, 'cgst_amount' => 900, 'sgst_amount' => 900,
            'total_amount' => 10000, 'grand_total' => 11800, 'total_paid' => 11800, 'payment_method' => 'cash', 'bill_type' => 'pakka',
        ]);
        SaleItem::create(['sale_invoice_id' => $gstBill->id, 'product_id' => $phone->id, 'quantity' => 1, 'unit_price' => 11800, 'total' => 11800]);

        // bill without GST: the price is the price
        $plainBill = SaleInvoice::create([
            'invoice_no' => 'S-PLAIN', 'shop_id' => $shop->id, 'customer_id' => $customer->id, 'user_id' => $owner->id,
            'sale_date' => now()->toDateString(), 'calculate_gst' => false,
            'total_amount' => 5000, 'grand_total' => 5000, 'total_paid' => 5000, 'payment_method' => 'cash', 'bill_type' => 'kaccha',
        ]);
        SaleItem::create(['sale_invoice_id' => $plainBill->id, 'product_id' => $kaccha->id, 'quantity' => 1, 'unit_price' => 5000, 'total' => 5000]);

        $data = $this->actingAs($owner)->getJson('/api/stocks/daily-ledger?' . http_build_query([
            'from_date' => now()->toDateString(), 'to_date' => now()->toDateString(),
        ]))->assertOk()->json();

        $sales = collect($data['days'][0]['sales'])->keyBy('product_name');
        $this->assertEquals(10000, (float) $sales['IPHONE 15']['sale_price_ex_gst']);
        $this->assertEquals(1000, (float) $sales['IPHONE 15']['profit']);   // not 2,800
        $this->assertEquals(1000, (float) $sales['Y11']['profit']);         // 5,000 − 4,000, no GST on that bill
        $this->assertEquals(2000, (float) $data['days'][0]['profit']);
        $this->assertEquals(2000, (float) $data['total_profit']);
    }
}
