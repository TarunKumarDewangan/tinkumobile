<?php

namespace Tests\Feature;

use App\Models\{Category, Customer, Entity, Inventory, Ledger, OldMobilePurchase, Product, SaleInvoice, Shop, Transaction, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Exchange credit already spent on a bill: the 2nd hand purchase behind it
 * can't be removed any more, and Settings > Check finds and corrects records
 * where that happened before.
 */
class DataCheckTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $user;
    private Customer $customer;
    private Product $phone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Shop::create(['name' => 'S', 'address' => 'x', 'phone' => '1234567890']);
        $this->user = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        Category::create(['name' => 'Mobile Old', 'slug' => 'mobile-old']);
        $new = Category::create(['name' => 'Mobile New', 'slug' => 'mobile-new']);
        $this->customer = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Aman Test', 'phone' => '9999900001']);
        $this->phone = Product::create(['name' => 'V80', 'sku' => 'V80', 'selling_price' => 10000, 'purchase_price' => 8000, 'category_id' => $new->id]);
        Inventory::create(['shop_id' => $this->shop->id, 'product_id' => $this->phone->id, 'stock' => 5]);
        $this->actingAs($this->user);
    }

    private function pin(): array
    {
        $t = 'pin-' . uniqid();
        Cache::put("pin_token:{$t}", $this->user->id, 60);
        return ['X-Pin-Token' => $t];
    }

    private function buyOld(array $extra = []): int
    {
        return $this->postJson('/api/old-mobiles', $extra + [
            'customer_id' => $this->customer->id, 'model_name' => 'One Plus 7 Pro', 'purchase_date' => now()->toDateString(),
            'shop_id' => $this->shop->id, 'purchase_price' => 3000, 'is_exchange' => true, 'exchange_credit_mode' => 'reserve',
        ])->assertStatus(201)->json('id');
    }

    /** ₹10,000 bill: ₹7,000 cash + ₹3,000 exchange credit. */
    private function sell(string $billType = 'pakka'): int
    {
        return $this->postJson('/api/sale-invoices', [
            'sale_date' => now()->toDateString(), 'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'customer_name' => $this->customer->name,
            'payment_method' => 'cash', 'bill_type' => $billType, 'calculate_gst' => false,
            'items' => [['product_id' => $this->phone->id, 'quantity' => 1, 'unit_price' => 10000, 'subtotal' => 10000]],
            'subtotal' => 10000, 'discount' => 0, 'total' => 10000, 'total_paid' => 7000, 'exchange_paid' => 3000,
        ])->assertStatus(201)->json('id');
    }

    private function wallet(): float { return (float) $this->customer->fresh()->exchange_credit_balance; }

    private function entityId(): int
    {
        return Entity::where('relation_type', Customer::class)->where('relation_id', $this->customer->id)->value('id');
    }

    private function balance(): float
    {
        return round((float) Ledger::where('entity_id', $this->entityId())->sum('debit') - (float) Ledger::where('entity_id', $this->entityId())->sum('credit'), 2);
    }

    private function cases(): array { return $this->getJson('/api/data-check')->assertOk()->json(); }

    private function only(string $type): array
    {
        $cases = $this->cases();
        $this->assertSame([$type], array_column($cases, 'type'));
        return $cases[0];
    }

    private function fix(array $case, string $action, array $extra = [])
    {
        return $this->withHeaders($this->pin())->postJson('/api/data-check/fix', ['key' => $case['key'], 'action' => $action] + $extra);
    }

    /** What the old delete did: purchase, stock and its legs gone, the bill untouched. */
    private function oldStyleDelete(int $id): void
    {
        $p = OldMobilePurchase::find($id);
        Transaction::where('entity_type', OldMobilePurchase::class)->where('entity_id', $id)->get()->each->delete();
        Inventory::removeStock($p->shop_id, $p->product_id, 1);
        Product::whereKey($p->product_id)->forceDelete();
        $p->delete();
    }

    public function test_healthy_records_show_nothing()
    {
        $this->buyOld();
        $this->sell();
        $this->buyOld(['model_name' => 'Cash One', 'is_exchange' => false]);
        $this->buyOld(['model_name' => 'Adjust One', 'exchange_credit_mode' => 'adjust']);
        $this->buyOld(['model_name' => 'Later One', 'is_exchange' => false, 'pay_later' => true]);
        $this->assertSame([], $this->cases());
        $this->artisan('data:check')->expectsOutput('No problem cases found.')->assertSuccessful();
    }

    public function test_purchase_whose_credit_is_spent_cannot_be_deleted_until_the_bill_is_cancelled()
    {
        $old = $this->buyOld();
        $sale = $this->sell();
        $no = SaleInvoice::find($sale)->invoice_no;

        $res = $this->deleteJson("/api/old-mobiles/{$old}")->assertStatus(422);
        $this->assertStringContainsString($no, $res->json('message'));
        $this->assertNotNull(OldMobilePurchase::find($old));
        $this->assertSame([], $this->cases());

        $this->withHeaders($this->pin())->postJson("/api/sale-invoices/{$sale}/cancel")->assertOk();
        $this->assertEquals(3000, $this->wallet());
        $this->deleteJson("/api/old-mobiles/{$old}")->assertOk();
        $this->assertEquals(0, $this->wallet());
        $this->assertEquals(0, $this->balance());
        $this->assertSame([], $this->cases());
    }

    public function test_purchase_rows_cannot_be_deleted_or_edited_from_the_ledger()
    {
        $old = $this->buyOld(['exchange_credit_amount' => 2000]);
        $legs = Transaction::where('entity_type', OldMobilePurchase::class)->where('entity_id', $old)->get();
        $this->assertCount(3, $legs);
        foreach ($legs as $tx) $this->deleteJson("/api/transactions/{$tx->id}")->assertStatus(422);
        $this->putJson('/api/transactions/' . $legs->firstWhere('category', 'OLD_MOBILE_PURCHASE')->id, [
            'amount' => 1, 'payment_mode' => 'CASH', 'category' => 'OLD_MOBILE_PURCHASE', 'transaction_date' => now()->toDateString(),
        ])->assertStatus(422);
        $this->assertCount(3, Transaction::where('entity_type', OldMobilePurchase::class)->where('entity_id', $old)->get());
    }

    public function test_credit_without_phone_can_be_charged_to_the_customer()
    {
        $old = $this->buyOld();
        $sale = $this->sell();
        $this->oldStyleDelete($old);
        $this->assertEquals(0, $this->balance()); // the bug: nothing shown as due

        $case = $this->only('credit_without_phone');
        $this->assertEquals(3000, $case['amount']);
        $this->fix($case, 'charge_customer')->assertOk();
        $this->assertEquals(3000, $this->balance());
        $this->assertSame([], $this->cases());
        $this->fix($case, 'charge_customer')->assertStatus(409); // second click does nothing
        $this->assertEquals(3000, $this->balance());

        $row = collect($this->getJson("/api/ledgers/statement/{$this->entityId()}")->json('entries'))->firstWhere('display_type', 'EXCHANGE_CREDIT_CORRECTION');
        $this->assertEquals(3000, $row['debit']);

        // Cancelling the bill later still adds up: ₹3,000 due against a ₹3,000 wallet.
        $this->withHeaders($this->pin())->postJson("/api/sale-invoices/{$sale}/cancel")->assertOk();
        $this->assertSame([], $this->cases());
    }

    public function test_credit_without_phone_can_be_corrected_by_restoring_the_purchase()
    {
        $old = $this->buyOld();
        $this->sell();
        $this->oldStyleDelete($old);

        $case = $this->only('credit_without_phone');
        $this->fix($case, "restore_purchase:{$old}", ['imei' => '865166047576874'])->assertOk();
        $p = OldMobilePurchase::where('customer_id', $this->customer->id)->sole();
        $this->assertSame('865166047576874', $p->imei);
        $this->assertEquals(3000, $p->purchase_price);
        $this->assertEquals(1, Inventory::where('product_id', $p->product_id)->value('stock'));
        $this->assertEquals(0, $this->wallet());
        $this->assertEquals(0, $this->balance());
        $this->assertSame([], $this->cases());
    }

    public function test_phantom_wallet_credit_is_found_and_cleared()
    {
        $old = $this->buyOld();
        $sale = $this->sell();
        $this->oldStyleDelete($old);
        $this->withHeaders($this->pin())->postJson("/api/sale-invoices/{$sale}/cancel")->assertOk();
        $this->assertEquals(3000, $this->wallet()); // spendable credit for no phone

        $case = $this->only('wallet_wrong');
        $this->fix($case, 'set_wallet')->assertOk();
        $this->assertEquals(0, $this->wallet());
        $this->assertSame([], $this->cases());

        // And a wallet that is too low is raised.
        $this->buyOld();
        Customer::whereKey($this->customer->id)->update(['exchange_credit_balance' => 0]);
        $this->fix($this->only('wallet_wrong'), 'set_wallet')->assertOk();
        $this->assertEquals(3000, $this->wallet());
    }

    public function test_purchase_rows_removed_from_the_ledger_are_rebuilt()
    {
        $old = $this->buyOld();
        $this->sell();
        // What the ledger's Delete button did before it was blocked.
        foreach (Transaction::where('entity_type', OldMobilePurchase::class)->where('entity_id', $old)->get() as $tx) {
            Ledger::whereIn('voucher_type', ['RECEIPT', 'PAYMENT'])->where('voucher_id', $tx->id)->delete();
            $tx->forceDelete();
        }
        $case = $this->only('purchase_entries_removed');
        $this->fix($case, 'rebuild_entries')->assertOk();
        $this->assertCount(2, Transaction::where('entity_type', OldMobilePurchase::class)->where('entity_id', $old)->get());
        $this->assertEquals(0, $this->wallet());
        $this->assertEquals(0, $this->balance());
        $this->assertSame([], $this->cases());
    }

    public function test_entries_left_behind_by_a_cancelled_bill_are_removed()
    {
        $this->buyOld();
        $sale = $this->sell();
        SaleInvoice::whereKey($sale)->update(['is_cancelled' => true, 'wallet_credit_used' => 0]);
        Customer::whereKey($this->customer->id)->update(['exchange_credit_balance' => 3000]);

        $case = $this->only('cancelled_bill_entries');
        $this->fix($case, 'remove_entries')->assertOk();
        $this->assertEquals(0, $this->balance());
        $this->assertSame([], $this->cases());
    }

    public function test_kaccha_to_pakka_does_not_give_the_credit_back_twice()
    {
        $this->buyOld();
        $kaccha = $this->sell('kaccha');
        $pakka = $this->postJson("/api/sale-invoices/{$kaccha}/convert-to-pakka")->assertStatus(201)->json('id');
        $this->only('bill_counted_twice');
        foreach ([$kaccha, $pakka] as $id) {
            $this->withHeaders($this->pin())->postJson("/api/sale-invoices/{$id}/cancel")->assertOk();
        }
        $this->assertEquals(3000, $this->wallet());
    }

    public function test_deleted_then_restored_bill_does_not_give_the_credit_back_twice()
    {
        $this->buyOld();
        $sale = $this->sell();
        $this->withHeaders($this->pin())->deleteJson("/api/sale-invoices/{$sale}")->assertOk();
        $this->withHeaders($this->pin())->postJson('/api/trash/restore', ['type' => 'sale_invoice', 'id' => $sale])->assertOk();
        $this->only('bill_without_items');
        $this->withHeaders($this->pin())->deleteJson("/api/sale-invoices/{$sale}")->assertOk();
        $this->assertEquals(3000, $this->wallet());
    }

    public function test_ignored_case_stays_marked_and_access_is_restricted()
    {
        $this->oldStyleDelete(tap($this->buyOld(), fn () => $this->sell()));
        $case = $this->only('credit_without_phone');
        $this->postJson('/api/data-check/ignore', ['key' => $case['key'], 'ignored' => true])->assertOk();
        $this->assertTrue($this->cases()[0]['ignored']);
        $this->postJson('/api/data-check/ignore', ['key' => $case['key'], 'ignored' => false])->assertOk();
        $this->assertFalse($this->cases()[0]['ignored']);

        $this->flushHeaders()->postJson('/api/data-check/fix', ['key' => $case['key'], 'action' => 'charge_customer'])->assertStatus(403);
        $staff = User::factory()->create(['shop_id' => $this->shop->id]);
        $this->actingAs($staff)->getJson('/api/data-check')->assertStatus(403);
        $this->actingAs($staff)->postJson('/api/data-check/ignore', ['key' => 'x', 'ignored' => true])->assertStatus(403);
    }
}
