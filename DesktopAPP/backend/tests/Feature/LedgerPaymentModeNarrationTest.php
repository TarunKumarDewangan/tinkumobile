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
}
