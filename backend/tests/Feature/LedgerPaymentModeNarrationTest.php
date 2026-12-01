<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\Shop;
use App\Models\Entity;
use App\Models\Transaction;

/**
 * Ledger and Daybook money rows say how the money moved (UPI, bank, cash…)
 * in both the Mode field and the narration.
 */
class LedgerPaymentModeNarrationTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $owner;
    private Entity $party;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Shop::create(['name' => 'Test Shop', 'address' => 'x', 'phone' => '1234567890']);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        $this->party = Entity::create(['shop_id' => $this->shop->id, 'type' => 'SHOP_CUSTOMER', 'name' => 'LAXMI MOBILE', 'opening_balance' => 0]);
    }

    private function tx(string $type, string $mode, float $amount, string $desc): void
    {
        Transaction::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->owner->id,
            'transaction_date' => now()->toDateString(), 'amount' => $amount, 'type' => $type,
            'payment_mode' => $mode, 'category' => 'ENTITY_SETTLEMENT', 'description' => $desc,
            'accounting_entity_id' => $this->party->id, 'entity_name' => $this->party->name,
            'entity_type' => Entity::class, 'entity_id' => $this->party->id,
        ]);
    }

    public function test_statement_and_daybook_name_the_payment_mode()
    {
        $this->tx('IN', 'UPI', 20000, 'Manual settlement for LAXMI MOBILE');
        $this->tx('IN', 'CASH', 5000, 'Manual settlement for LAXMI MOBILE');
        $this->tx('OUT', 'SBI BANK', 3000, 'Refund');

        $rows = collect($this->actingAs($this->owner)->getJson("/api/ledgers/statement/{$this->party->id}")->assertOk()->json('entries'));
        $byAmount = fn ($rows, $amt) => $rows->first(fn ($r) => (float) $r['credit'] == $amt || (float) $r['debit'] == $amt);

        $upi = $byAmount($rows, 20000);
        $this->assertSame('UPI', $upi['payment_mode']);
        $this->assertSame('Received via UPI - Manual settlement for LAXMI MOBILE', $upi['particulars']);
        $this->assertSame('Cash Received - Manual settlement for LAXMI MOBILE', $byAmount($rows, 5000)['particulars']);
        $this->assertSame('CASH', $byAmount($rows, 5000)['payment_mode']);
        $this->assertSame('Paid via SBI BANK - Refund', $byAmount($rows, 3000)['particulars']);

        $day = collect($this->actingAs($this->owner)->getJson('/api/ledgers/daybook?' . http_build_query([
            'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
        ]))->assertOk()->json('entries'));
        $this->assertSame('Received via UPI - Manual settlement for LAXMI MOBILE', $byAmount($day, 20000)['particulars']);
        $this->assertSame('SBI BANK', $byAmount($day, 3000)['payment_mode']);
    }

    public function test_daybook_bill_rows_list_how_they_were_paid()
    {
        $customer = \App\Models\Customer::create(['name' => 'RADHESHYAM PATEL', 'phone' => '6261650722']);
        Entity::firstOrCreate(['name' => 'RADHESHYAM PATEL'], ['type' => 'CUSTOMER', 'opening_balance' => 0]);
        $sale = \App\Models\SaleInvoice::create([
            'invoice_no' => 'SAL-1', 'shop_id' => $this->shop->id, 'customer_id' => $customer->id, 'user_id' => $this->owner->id,
            'sale_date' => now()->toDateString(), 'total_amount' => 15000, 'grand_total' => 15000, 'total_paid' => 15000,
            'payment_method' => 'cash', 'bill_type' => 'kaccha',
        ]);
        $unpaid = \App\Models\SaleInvoice::create([
            'invoice_no' => 'SAL-2', 'shop_id' => $this->shop->id, 'customer_id' => $customer->id, 'user_id' => $this->owner->id,
            'sale_date' => now()->toDateString(), 'total_amount' => 900, 'grand_total' => 900, 'total_paid' => 0,
            'payment_method' => 'cash', 'bill_type' => 'kaccha',
        ]);
        $pay = fn($mode, $amt, $extra = []) => Transaction::create($extra + [
            'shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'transaction_date' => now()->toDateString(),
            'type' => 'IN', 'amount' => $amt, 'payment_mode' => $mode, 'category' => 'SALE',
            'entity_type' => \App\Models\SaleInvoice::class, 'entity_id' => $sale->id,
        ]);
        $first = $pay('CASH', 10000);
        $pay('UPI', 5000);
        $pay('UPI', 5000, ['mirror_of_transaction_id' => $first->id, 'is_internal_transfer' => true]); // bank copy, not a payment

        $day = collect($this->actingAs($this->owner)->getJson('/api/ledgers/daybook?' . http_build_query([
            'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addDay()->toDateString(),
        ]))->assertOk()->json('entries'));

        $row = $day->first(fn($r) => $r['voucher_type'] === 'SALE' && $r['voucher_id'] === $sale->id);
        $this->assertEqualsCanonicalizing(
            [['mode' => 'CASH', 'amount' => 10000], ['mode' => 'UPI', 'amount' => 5000]],
            $row['payment_modes']
        );
        $this->assertSame([], $day->first(fn($r) => $r['voucher_type'] === 'SALE' && $r['voucher_id'] === $unpaid->id)['payment_modes']);
    }
}
