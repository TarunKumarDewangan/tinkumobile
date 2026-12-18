<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Entity;
use App\Models\Ledger;
use App\Models\SaleFinancePlan;
use App\Models\SaleInvoice;
use App\Models\Shop;
use App\Models\User;
use App\Services\AccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A Shop Finance processing fee / interest is posted to the customer's ledger
 * on its own. Cancelling or deleting the bill must take it away too, and
 * fix:cancelled-sale-fees cleans up the rows older bills left behind.
 */
class CancelledSaleFinanceFeeTest extends TestCase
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
        $this->customer = Customer::create(['name' => 'DEMO', 'phone' => '9000000002']);
        $this->entity = Entity::firstOrCreate(['name' => 'DEMO'], ['type' => 'CUSTOMER', 'opening_balance' => 0]);
    }

    private function pin(): array
    {
        $t = 'pin-' . uniqid();
        Cache::put("pin_token:{$t}", $this->owner->id, 60);
        return ['X-Pin-Token' => $t];
    }

    /** A bill sold on a personal EMI with a ₹2,500 processing fee, nothing paid. */
    private function saleWithFee(string $no = 'SAL-PKK-3859', string $feeType = 'SHOP_FINANCE_PROCESSING_FEE'): SaleInvoice
    {
        $sale = SaleInvoice::create([
            'invoice_no' => $no, 'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id,
            'user_id' => $this->owner->id, 'sale_date' => now()->toDateString(),
            'total_amount' => 20000, 'grand_total' => 20000, 'total_paid' => 0,
            'payment_method' => 'cash', 'bill_type' => 'pakka', 'accounting_entity_id' => $this->entity->id,
        ]);
        app(AccountingService::class)->post($this->entity->id, $sale->sale_date, $feeType, $sale->id,
            "Shop Finance processing fee for Invoice #{$no}", 2500, 0, $this->shop->id, $this->owner->id);
        return $sale;
    }

    private function balance(): float
    {
        return (float) $this->actingAs($this->owner)->getJson("/api/ledgers/statement/{$this->entity->id}")->assertOk()->json('closing_balance');
    }

    private function cachedBalance(): ?float
    {
        $v = DB::table('entity_balances')->where('entity_id', $this->entity->id)->value('net_balance');
        return $v === null ? null : (float) $v;
    }

    public function test_cancelling_a_bill_removes_its_processing_fee()
    {
        $sale = $this->saleWithFee();
        $this->assertEqualsWithDelta(22500, $this->balance(), 0.01);

        $this->actingAs($this->owner)->withHeaders($this->pin())->postJson("/api/sale-invoices/{$sale->id}/cancel")->assertOk();

        $this->assertSame(0, Ledger::where('voucher_type', 'SHOP_FINANCE_PROCESSING_FEE')->count());
        $this->assertSame(1, Ledger::onlyTrashed()->where('voucher_type', 'SHOP_FINANCE_PROCESSING_FEE')->count()); // soft deleted
        $this->assertEqualsWithDelta(0, $this->balance(), 0.01);
        $this->assertEqualsWithDelta(0, $this->cachedBalance(), 0.01);
    }

    public function test_deleting_a_bill_removes_its_interest()
    {
        $sale = $this->saleWithFee('SAL-PKK-1111', 'SHOP_FINANCE_INTEREST');

        $this->actingAs($this->owner)->deleteJson("/api/sale-invoices/{$sale->id}")->assertOk();

        $this->assertSame(0, Ledger::where('voucher_type', 'SHOP_FINANCE_INTEREST')->count());
        $this->assertEqualsWithDelta(0, $this->balance(), 0.01);
    }

    public function test_a_live_bill_keeps_its_fee()
    {
        $live = $this->saleWithFee('SAL-PKK-LIVE');
        $other = $this->saleWithFee('SAL-PKK-GONE');
        $this->actingAs($this->owner)->deleteJson("/api/sale-invoices/{$other->id}")->assertOk();

        $this->assertSame(1, Ledger::where('voucher_type', 'SHOP_FINANCE_PROCESSING_FEE')->where('voucher_id', $live->id)->count());
    }

    public function test_command_lists_old_leftovers_and_removes_them_only_with_force()
    {
        // Old data: bills cancelled / deleted before the fix, fee left behind.
        $cancelled = $this->saleWithFee('SAL-OLD-CANCEL');
        $cancelled->updateQuietly(['is_cancelled' => true]);
        $deleted = $this->saleWithFee('SAL-OLD-DELETE', 'SHOP_FINANCE_INTEREST');
        $deleted->deleteQuietly();
        $live = $this->saleWithFee('SAL-LIVE');
        // A cancelled bill whose EMI plan already took money: listed, never touched.
        $paid = $this->saleWithFee('SAL-OLD-PAID');
        $paid->updateQuietly(['is_cancelled' => true]);
        SaleFinancePlan::create([
            'sale_invoice_id' => $paid->id, 'customer_id' => $this->customer->id, 'type' => 'PROCESSING_FEE',
            'principal' => 20000, 'total_payable' => 22500, 'total_paid' => 3000, 'status' => 'ACTIVE',
        ]);

        $this->artisan('fix:cancelled-sale-fees')
            ->expectsOutputToContain('SAL-OLD-CANCEL')
            ->expectsOutputToContain('Rows to remove: 2')
            ->assertSuccessful();
        $this->assertSame(4, Ledger::whereIn('voucher_type', SaleInvoice::FINANCE_CHARGE_TYPES)->count()); // dry run

        $this->artisan('fix:cancelled-sale-fees --force')->assertSuccessful();

        $left = Ledger::whereIn('voucher_type', SaleInvoice::FINANCE_CHARGE_TYPES)->pluck('voucher_id')->sort()->values()->all();
        $this->assertSame([$live->id, $paid->id], $left);
        $this->assertNotNull($this->cachedBalance());

        $this->artisan('fix:cancelled-sale-fees')->expectsOutputToContain('Rows to remove: 0')->assertSuccessful();
    }
}
