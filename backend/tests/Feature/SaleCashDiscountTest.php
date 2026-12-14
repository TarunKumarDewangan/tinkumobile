<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Entity;
use App\Models\Ledger;
use App\Models\SaleInvoice;
use App\Models\Shop;
use App\Models\Transaction;
use App\Models\User;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A cash discount lowers what the customer owes whether or not the receipt
 * shows it. It is stored as its own SALE_DISCOUNT ledger row, but ledger
 * and daybook show one line per bill, with the discount in the narration.
 */
class SaleCashDiscountTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $owner;
    private Customer $customer;
    private Entity $entity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Shop::create(['name' => 'Test Shop', 'address' => 'x', 'phone' => '1234567890']);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        $this->customer = Customer::create(['name' => 'URWASHI SAHU', 'phone' => '9000000001']);
        $this->entity = Entity::firstOrCreate(['name' => 'URWASHI SAHU'], ['type' => 'CUSTOMER', 'opening_balance' => 0]);
    }

    private function sale(array $extra = []): SaleInvoice
    {
        return SaleInvoice::create($extra + [
            'invoice_no' => 'SAL-PKK-D781', 'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id,
            'user_id' => $this->owner->id, 'sale_date' => now()->toDateString(),
            'total_amount' => 33050, 'cgst_amount' => 2974.5, 'sgst_amount' => 2974.5, 'calculate_gst' => true,
            'cash_discount' => 4000, 'is_cash_discount_on_bill' => false,
            'grand_total' => 34999, 'total_paid' => 25000, 'payment_method' => 'cash', 'bill_type' => 'pakka',
            'accounting_entity_id' => $this->entity->id,
        ]);
    }

    private function closing(): float
    {
        return (float) $this->actingAs($this->owner)->getJson("/api/ledgers/statement/{$this->entity->id}")->assertOk()->json('closing_balance');
    }

    public function test_a_hidden_cash_discount_still_lowers_the_grand_total()
    {
        $totals = app(InvoiceService::class)->calculateInclusiveTotals(
            ['cash_discount' => 4000, 'is_cash_discount_on_bill' => false, 'calculate_gst' => true, 'cgst_rate' => 9, 'sgst_rate' => 9],
            [['quantity' => 1, 'unit_price' => 38999]]
        );
        $this->assertEqualsWithDelta(34999, $totals['raw_grand_total'], 0.01);
        $this->assertEqualsWithDelta(5949, $totals['cgst_amount'] + $totals['sgst_amount'], 0.02); // GST stays on 38,999
    }

    public function test_ledger_stores_the_discount_row_but_shows_one_line_per_bill()
    {
        $sale = $this->sale();

        $rows = Ledger::where('voucher_id', $sale->id)->get()->keyBy('voucher_type');
        $this->assertEquals(38999, $rows['SALE']->debit);
        $this->assertEquals(4000, $rows['SALE_DISCOUNT']->credit);

        $entries = collect($this->actingAs($this->owner)->getJson("/api/ledgers/statement/{$this->entity->id}")->assertOk()->json('entries'));
        $this->assertCount(1, $entries);
        $this->assertEquals(34999, $entries[0]['debit']);
        $this->assertStringContainsString('Bill ₹38,999 − Cash discount ₹4,000', $entries[0]['particulars']);
        $this->assertEqualsWithDelta(34999, $this->closing(), 0.01);

        $day = collect($this->actingAs($this->owner)->getJson('/api/ledgers/daybook?' . http_build_query([
            'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
        ]))->assertOk()->json('entries'));
        $this->assertCount(1, $day->where('voucher_type', 'SALE'));
        $this->assertCount(0, $day->where('voucher_type', 'SALE_DISCOUNT'));
        $this->assertEquals(34999, $day->firstWhere('voucher_type', 'SALE')['debit']);

        // Paying the discounted amount settles the bill.
        $sale->update(['total_paid' => 34999]);
        $sale->updatePaymentStatus();
        $this->assertSame('paid', $sale->fresh()->payment_status);

        // Removing the discount removes its ledger row.
        $sale->update(['cash_discount' => 0, 'grand_total' => 38999]);
        $this->assertFalse(Ledger::where('voucher_type', 'SALE_DISCOUNT')->exists());
    }

    public function test_fix_command_brings_an_older_hidden_discount_bill_in_line()
    {
        // An older bill: grand_total still the full price, no discount row.
        $sale = $this->sale(['grand_total' => 38999]);
        Ledger::where('voucher_type', 'SALE_DISCOUNT')->forceDelete();
        DB::table('ledgers')->where('voucher_type', 'SALE')->update(['debit' => 38999]);
        Transaction::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'transaction_date' => now()->toDateString(),
            'amount' => 25000, 'type' => 'IN', 'payment_mode' => 'CASH', 'category' => 'SALE', 'description' => 'paid',
            'accounting_entity_id' => $this->entity->id, 'entity_name' => 'URWASHI SAHU',
            'entity_type' => SaleInvoice::class, 'entity_id' => $sale->id,
        ]);
        $this->assertEqualsWithDelta(13999, $this->closing(), 0.01);

        $this->artisan('sales:fix-cash-discounts')->assertExitCode(0);
        $this->assertEquals(38999, $sale->fresh()->grand_total); // dry run

        $this->artisan('sales:fix-cash-discounts', ['--force' => true])->assertExitCode(0);
        $this->assertEquals(34999, $sale->fresh()->grand_total);
        $this->assertEqualsWithDelta(9999, $this->closing(), 0.01);

        // --skip leaves a bill alone.
        $other = $this->sale(['invoice_no' => 'SAL-PKK-SKIP', 'grand_total' => 10000, 'cash_discount' => 500]);
        Ledger::where('voucher_id', $other->id)->where('voucher_type', 'SALE_DISCOUNT')->forceDelete();
        $this->artisan('sales:fix-cash-discounts', ['--force' => true, '--skip' => 'SAL-PKK-SKIP'])->assertExitCode(0);
        $this->assertEquals(10000, $other->fresh()->grand_total);
    }

    public function test_discount_report_totals_by_day_month_and_year()
    {
        $this->sale();
        $this->sale(['invoice_no' => 'SAL-PKK-2', 'cash_discount' => 500, 'is_cash_discount_on_bill' => true, 'discount' => 100]);

        foreach (['day', 'month', 'year'] as $g) {
            $res = $this->actingAs($this->owner)->getJson('/api/reports/discounts?group_by=' . $g)->assertOk();
            $p = $res->json('periods.0');
            $this->assertSame($g, $res->json('group_by'));
            $this->assertSame(2, $p['count']);
            $this->assertEquals(4000, $p['cash_hidden']);
            $this->assertEquals(500, $p['cash_shown']);
            $this->assertEquals(4600, $p['total']);
        }
    }
}
