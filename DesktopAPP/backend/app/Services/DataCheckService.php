<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Entity;
use App\Models\Ledger;
use App\Models\OldMobilePurchase;
use App\Models\SaleInvoice;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds records that no longer add up (Settings > Check). Looking only reads;
 * data changes only through fix(), one case at a time.
 *
 * Exchange wallet rule, per customer:
 *   should be = credit from 2nd hand purchases on record (Reserve mode)
 *             + corrections charged to the customer from this page
 *             - credit used on live bills
 * Below zero means a bill used credit whose purchase is gone. Otherwise the
 * stored wallet must equal it.
 */
class DataCheckService
{
    private const SALE_VOUCHERS = ['SALE', 'SALE_DISCOUNT', 'SALE_FINANCE', 'FINANCE_PENDING'];
    private const EPS = 0.01;

    public function __construct(private TransactionService $transactions, private EntityService $entities) {}

    /** Every open case, newest first. */
    public function run(): Collection
    {
        return collect()
            ->concat($this->walletCases())
            ->concat($this->missingPurchaseEntries())
            ->concat($this->deadSaleEntries())
            ->concat($this->deadPurchaseEntries())
            ->concat($this->billCases())
            ->sortByDesc('date')->values();
    }

    // ── Checks ──────────────────────────────────────────────────────────

    private function walletCases(): Collection
    {
        $given = OldMobilePurchase::where('is_exchange', true)->where('exchange_credit_mode', 'reserve')
            ->whereNotNull('customer_id')->get()->groupBy('customer_id');
        $used = $this->creditUsedOnBills()->groupBy('customer_id');
        $corrected = Transaction::where('category', 'EXCHANGE_CREDIT_CORRECTION')->where('entity_type', Customer::class)
            ->groupBy('entity_id')->selectRaw('entity_id, SUM(amount) as total')->pluck('total', 'entity_id');

        $ids = $given->keys()->concat($used->keys())->concat($corrected->keys())
            ->concat(Customer::where('exchange_credit_balance', '!=', 0)->pluck('id'))->unique()->values();
        $customers = Customer::whereIn('id', $ids)->get();
        $entityIds = $this->entityIdsFor($customers->pluck('id'));
        $deleted = $this->deletedPurchases($entityIds);

        $cases = collect();
        foreach ($customers as $c) {
            $bills = $used->get($c->id, collect());
            $purchases = $given->get($c->id, collect());
            $expected = round($purchases->sum(fn ($p) => $p->reservedCredit())
                + (float) ($corrected[$c->id] ?? 0) - $bills->sum('used'), 2);
            $wallet = round((float) $c->exchange_credit_balance, 2);
            $billRefs = $bills->map(fn ($b) => ['label' => "Bill #{$b['invoice_no']} (₹" . number_format($b['used']) . ')', 'to' => "/sales/{$b['id']}"])->values()->all();
            $entityId = $entityIds[$c->id] ?? null;

            if ($expected < -self::EPS) {
                $short = -$expected;
                $gone = $deleted->where('customer_id', $c->id)->values();
                $actions = [];
                if ($entityId) {
                    $actions[] = ['id' => 'charge_customer', 'label' => 'Customer par ₹' . number_format($short, 2) . ' baki likho',
                        'hint' => 'Phone liya hi nahi tha, ya wapas kar diya. Ledger me customer par itna baki jud jayega.'];
                    foreach ($gone->filter(fn ($g) => $g['amount'] <= $short + self::EPS) as $g) {
                        $actions[] = ['id' => "restore_purchase:{$g['purchase_id']}", 'label' => "{$g['model']} (₹" . number_format($g['amount']) . ') ki purchase wapas banao',
                            'hint' => 'Phone dukaan ne sach me liya tha. Purchase, stock aur ledger entries wapas banengi, customer ka baki nahi badlega.', 'asks_imei' => true];
                    }
                }
                $cases->push($this->make('credit_without_phone', $c->id, $short, [
                    'date' => $bills->max('sale_date'), 'customer' => $c, 'entity_id' => $entityId, 'refs' => $billRefs, 'actions' => $actions,
                    'detail' => 'Bill me ₹' . number_format($bills->sum('used'), 2) . ' exchange credit laga, par ₹' . number_format($short, 2)
                        . ' ki 2nd hand purchase system me nahi hai.'
                        . ($gone->isNotEmpty() ? ' Delete hui: ' . $gone->map(fn ($g) => "{$g['model']} ₹" . number_format($g['amount']) . " ({$g['deleted_at']})")->implode(', ') . '.' : ''),
                ]));
            }

            $should = max(0, $expected);
            if (abs($wallet - $should) > self::EPS) {
                $cases->push($this->make('wallet_wrong', $c->id, $wallet - $should, [
                    'date' => collect([$bills->max('sale_date'), $this->day($purchases->max('purchase_date'))])->filter()->max() ?? $this->day($c->updated_at),
                    'customer' => $c, 'entity_id' => $entityId, 'refs' => $billRefs,
                    'detail' => 'Exchange wallet me ₹' . number_format($wallet, 2) . ' hai, hisaab se ₹' . number_format($should, 2) . ' hona chahiye.',
                    'actions' => [['id' => 'set_wallet', 'label' => 'Wallet ₹' . number_format($should, 2) . ' karo',
                        'hint' => 'Sirf exchange wallet badlega. Ledger ka balance nahi badlega.']],
                ]));
            }
        }
        return $cases;
    }

    /** Wallet credit each live bill used. The ledger entry is the truth; a pakka copy of a kaccha bill never drew its own. */
    private function creditUsedOnBills(): Collection
    {
        $tx = Transaction::where('entity_type', SaleInvoice::class)->where('category', 'EXCHANGE_CREDIT_APPLIED')
            ->groupBy('entity_id')->selectRaw('entity_id, SUM(amount) as total')->pluck('total', 'entity_id');

        return SaleInvoice::where('is_cancelled', false)->whereNotNull('customer_id')
            ->where(fn ($q) => $q->where('wallet_credit_used', '>', 0)->orWhereIn('id', $tx->keys()))
            ->get(['id', 'invoice_no', 'customer_id', 'sale_date', 'wallet_credit_used', 'parent_bill_id'])
            ->map(fn ($s) => [
                'id' => $s->id, 'invoice_no' => $s->invoice_no, 'customer_id' => $s->customer_id, 'sale_date' => $this->day($s->sale_date),
                'used' => (float) ($tx[$s->id] ?? ($s->parent_bill_id ? 0 : $s->wallet_credit_used)),
            ])->filter(fn ($s) => $s['used'] > 0)->values();
    }

    /** Full-exchange purchases that were deleted, rebuilt from their trashed ledger legs. */
    private function deletedPurchases(Collection $entityIds): Collection
    {
        $customerOf = $entityIds->flip();
        $legs = Transaction::onlyTrashed()->where('entity_type', OldMobilePurchase::class)
            ->whereIn('category', ['OLD_MOBILE_PURCHASE', 'OLD_MOBILE_EXCHANGE'])
            ->whereIn('accounting_entity_id', $entityIds->values())
            ->whereNotIn('entity_id', OldMobilePurchase::select('id'))
            ->orderBy('id')->get()->groupBy('entity_id');

        return $legs->map(function ($group, $purchaseId) use ($customerOf) {
            // Edits leave older trashed legs behind; the last ones are current.
            $payable = $group->where('category', 'OLD_MOBILE_PURCHASE')->where('type', 'IN')->last();
            $wallet = $group->where('category', 'OLD_MOBILE_EXCHANGE')->where('type', 'OUT')->last();
            if (!$payable || !$wallet || abs($payable->amount - $wallet->amount) > self::EPS) return null;
            if (!preg_match('/\(payable\): (.+) from /', (string) $payable->description, $m)) return null;
            return [
                'purchase_id' => (int) $purchaseId, 'customer_id' => $customerOf[$payable->accounting_entity_id],
                'model' => $m[1], 'amount' => (float) $payable->amount, 'date' => $this->day($payable->transaction_date),
                'shop_id' => $payable->shop_id, 'deleted_at' => $payable->deleted_at->format('d M Y'),
            ];
        })->filter()->values();
    }

    /**
     * A 2nd hand purchase on record whose ledger rows were removed by hand.
     * Only flagged when the removed row is still in the ledger's trash, so old
     * purchases that never had such rows don't show up.
     */
    private function missingPurchaseEntries(): Collection
    {
        $label = fn (?string $text) => mb_strtoupper(preg_replace('/ from .*$/s', '', preg_replace('/^.*? - /s', '', (string) $text)));
        $removed = Ledger::onlyTrashed()->whereIn('voucher_type', ['RECEIPT', 'PAYMENT'])
            ->where(fn ($q) => $q->where('particulars', 'like', '%ld mobile purchase%')->orWhere('particulars', 'like', "%Kept in customer's wallet%"))
            ->get(['entity_id', 'particulars'])
            ->mapWithKeys(fn ($l) => [$l->entity_id . '|' . $label($l->particulars) => true]);
        if ($removed->isEmpty()) return collect();

        $purchases = OldMobilePurchase::with('customer')->where('purchase_price', '>', 0)->whereNotNull('customer_id')->get();
        $entityIds = $this->entityIdsFor($purchases->pluck('customer_id'));
        $live = Transaction::where('entity_type', OldMobilePurchase::class)->get(['entity_id', 'category', 'type'])->groupBy('entity_id');

        $cases = collect();
        foreach ($purchases as $p) {
            $entityId = $entityIds[$p->customer_id] ?? null;
            if (!$entityId || !$p->customer) continue;
            $has = $live->get($p->id, collect());
            $wasRemoved = fn (string $text) => isset($removed[$entityId . '|' . mb_strtoupper($text)]);

            $missing = [];
            if (!$has->contains('category', 'OLD_MOBILE_PURCHASE') && $wasRemoved("Old mobile purchase (payable): {$p->model_name}")) $missing[] = '2ND HAND PURCHASE';
            if ($p->reservedCredit() > 0 && !$has->contains('category', 'OLD_MOBILE_EXCHANGE') && $wasRemoved("Kept in customer's wallet for next purchase: {$p->model_name}")) $missing[] = 'EXCHANGE CREDIT GIVEN';
            $paymentGone = !$has->contains('category', 'OLD_MOBILE_PURCHASE_PAYMENT')
                && $p->purchase_price - $p->creditAmount() > self::EPS && (!$p->pay_later || $p->paid_now_amount > 0)
                && ($wasRemoved("Cash paid for old mobile purchase: {$p->model_name}") || $wasRemoved("Part paid now for old mobile purchase: {$p->model_name}"));
            if ($paymentGone) $missing[] = 'PAYMENT';
            if (!$missing) continue;

            $cases->push($this->make('purchase_entries_removed', $p->id, (float) $p->purchase_price, [
                'date' => $this->day($p->purchase_date), 'customer' => $p->customer, 'entity_id' => $entityId,
                'refs' => [['label' => "2nd hand #{$p->id} {$p->model_name}", 'to' => '/old-mobiles']],
                'detail' => "{$p->model_name} ki purchase hai, par ledger se ye entry hati hui hai: " . implode(', ', $missing) . '.'
                    . ($paymentGone ? ' Paisa kis mode se diya tha ye pata nahi, isliye Old/2nd Mobile me us purchase ko Edit karke Save karo.' : ''),
                'actions' => $paymentGone ? [] : [['id' => 'rebuild_entries', 'label' => 'Entries dobara banao',
                    'hint' => 'Hati hui ledger entries purani tarikh par wapas banengi. Wallet nahi badlega.']],
            ], implode('+', $missing)));
        }
        return $cases;
    }

    /** Ledger/cash entries still live although their bill was cancelled or deleted. */
    private function deadSaleEntries(): Collection
    {
        $tx = Transaction::where('entity_type', SaleInvoice::class)->whereNotIn('entity_id', $this->liveBillIds())->get();
        $rows = Ledger::whereIn('voucher_type', self::SALE_VOUCHERS)->whereNotIn('voucher_id', $this->liveBillIds())->get();
        $billIds = $tx->pluck('entity_id')->concat($rows->pluck('voucher_id'))->unique();
        $bills = SaleInvoice::withTrashed()->with(['customer' => fn ($q) => $q->withTrashed()])->whereIn('id', $billIds)->get()->keyBy('id');

        return $billIds->map(function ($id) use ($tx, $rows, $bills) {
            $bill = $bills->get($id);
            $billTx = $tx->where('entity_id', $id);
            $billRows = $rows->where('voucher_id', $id);
            $amount = $billTx->sum('amount') + $billRows->sum('debit') + $billRows->sum('credit');
            $first = $billTx->first();
            return $this->make('cancelled_bill_entries', $id, $amount, [
                'date' => $this->day($bill->sale_date ?? $first?->transaction_date ?? $billRows->first()?->date),
                'customer' => $bill?->customer, 'customer_name' => $bill?->customer_name ?? $first?->entity_name,
                'entity_id' => $billRows->first()?->entity_id ?? $first?->accounting_entity_id, 'refs' => [],
                'detail' => 'Bill ' . ($bill ? "#{$bill->invoice_no} " . ($bill->trashed() ? 'delete' : 'cancel') . ' ho chuka hai' : "ID {$id} system me nahi hai")
                    . ', par uski entry abhi bhi chalu hai: ' . $billTx->map(fn ($t) => "{$t->category} ₹" . number_format($t->amount, 2))
                        ->concat($billRows->map(fn ($l) => "{$l->voucher_type} ₹" . number_format($l->debit + $l->credit, 2)))->implode(', ') . '.',
                'actions' => [['id' => 'remove_entries', 'label' => 'Bachi entries hatao', 'hint' => 'Sirf is cancel/delete bill ki bachi entries hatengi.']],
            ]);
        })->values();
    }

    /** Entries still live although their 2nd hand purchase record is gone. */
    private function deadPurchaseEntries(): Collection
    {
        return Transaction::where('entity_type', OldMobilePurchase::class)
            ->whereNotIn('entity_id', OldMobilePurchase::select('id'))->get()->groupBy('entity_id')
            ->map(fn ($group, $id) => $this->make('deleted_purchase_entries', $id, $group->sum('amount'), [
                'date' => $this->day($group->first()->transaction_date), 'customer_name' => $group->first()->entity_name,
                'entity_id' => $group->first()->accounting_entity_id, 'refs' => [],
                'detail' => '2nd hand purchase delete ho chuki hai, par uski entry abhi bhi chalu hai: '
                    . $group->map(fn ($t) => "{$t->description} ₹" . number_format($t->amount, 2))->implode(', ') . '.',
                'actions' => [['id' => 'remove_entries', 'label' => 'Bachi entries hatao', 'hint' => 'Sirf is delete hui purchase ki bachi entries hatengi.']],
            ]))->values();
    }

    /** Bills counted twice (kaccha and its pakka copy), or restored from Trash without their items. Shown only. */
    private function billCases(): Collection
    {
        $double = SaleInvoice::with('customer')->where('is_cancelled', false)->whereNotNull('parent_bill_id')
            ->whereIn('parent_bill_id', $this->liveBillIds())->get();
        $parents = SaleInvoice::whereIn('id', $double->pluck('parent_bill_id'))->pluck('invoice_no', 'id');
        $empty = SaleInvoice::with('customer')->where('is_cancelled', false)->doesntHave('items')->where('grand_total', '>', 0)->get();
        $entityIds = $this->entityIdsFor($double->concat($empty)->pluck('customer_id'));

        $row = fn ($type, $s, $refs, $detail) => $this->make($type, $s->id, (float) $s->grand_total, [
            'date' => $this->day($s->sale_date), 'customer' => $s->customer, 'customer_name' => $s->customer_name,
            'entity_id' => $entityIds[$s->customer_id] ?? null, 'refs' => $refs, 'detail' => $detail, 'actions' => [],
        ]);
        $ref = fn ($id, $no) => ['label' => "Bill #{$no}", 'to' => "/sales/{$id}"];

        return $double->map(fn ($s) => $row('bill_counted_twice', $s,
                [$ref($s->parent_bill_id, $parents[$s->parent_bill_id]), $ref($s->id, $s->invoice_no)],
                "Kaccha bill #{$parents[$s->parent_bill_id]} aur uska pakka bill #{$s->invoice_no} dono chalu hain, isliye customer par bill do baar juda hai. Dono bill dekh kar tay karo."))
            ->concat($empty->map(fn ($s) => $row('bill_without_items', $s, [$ref($s->id, $s->invoice_no)],
                "Bill #{$s->invoice_no} chalu hai par usme koi item nahi hai (aksar Trash se wapas laya hua). Bill dekh kar Edit ya delete karo.")));
    }

    // ── Fixes ───────────────────────────────────────────────────────────

    /**
     * Apply one action to one case. The case is looked up again inside the
     * transaction, so a second click or an already-corrected case does nothing.
     * Returns the case, or null when it is no longer open.
     */
    public function fix(string $key, string $action, ?string $imei, $user): ?array
    {
        return DB::transaction(function () use ($key, $action, $imei, $user) {
            // type:id:amount — lock the customer first so two fixes can't overlap.
            [$type, $id] = array_pad(explode(':', $key), 2, null);
            if (in_array($type, ['credit_without_phone', 'wallet_wrong'], true)) {
                Customer::lockForUpdate()->find($id);
            }
            $case = $this->run()->firstWhere('key', $key);
            if (!$case || !collect($case['actions'])->contains('id', $action)) return null;

            [$name, $arg] = array_pad(explode(':', $action), 2, null);
            match ($name) {
                'charge_customer'  => $this->chargeCustomer($case, $user),
                'restore_purchase' => $this->restorePurchase($case, (int) $arg, $imei, $user),
                'set_wallet'       => Customer::whereKey($id)->decrement('exchange_credit_balance', $case['amount']),
                'rebuild_entries'  => $this->rebuildEntries((int) $id),
                'remove_entries'   => $this->removeEntries($type, (int) $id),
            };
            if ($case['entity_id'] && $entity = Entity::find($case['entity_id'])) $this->entities->syncBalance($entity);
            return $case;
        });
    }

    private function chargeCustomer(array $case, $user): void
    {
        $customer = Customer::findOrFail($case['customer_id']);
        // EXCHANGE mode: not a cash movement, so no cash or bank report counts it.
        $this->transactions->recordForModel($customer, [
            'type' => 'OUT', 'category' => 'EXCHANGE_CREDIT_CORRECTION', 'amount' => $case['amount'], 'payment_mode' => 'EXCHANGE',
            'description' => 'Correction: credit used on ' . collect($case['refs'])->pluck('label')->implode(', ') . ' but the 2nd hand phone is not on record',
            'accounting_entity_id' => $case['entity_id'], 'transaction_date' => now()->toDateString(),
            'shop_id' => $user->shop_id, 'user_id' => $user->id,
        ]);
    }

    private function restorePurchase(array $case, int $oldId, ?string $imei, $user): void
    {
        $customer = Customer::findOrFail($case['customer_id']);
        $gone = $this->deletedPurchases($this->entityIdsFor(collect([$customer->id])))->firstWhere('purchase_id', $oldId);

        $purchase = OldMobilePurchase::create([
            'shop_id' => $gone['shop_id'], 'customer_id' => $customer->id, 'user_id' => $user->id, 'model_name' => $gone['model'],
            'imei' => $imei, 'purchase_price' => $gone['amount'], 'selling_price' => 0, 'purchase_date' => $gone['date'],
            'is_exchange' => true, 'exchange_credit_mode' => 'reserve', 'pay_later' => false,
            'condition_note' => "Restored from Check page (was #{$oldId})",
        ]);
        $product = \App\Models\Product::create([
            'category_id' => \App\Models\Category::mobileOldId(), 'name' => $purchase->model_name,
            'sku' => \App\Models\Product::generateSku($purchase->model_name), 'imei' => $imei,
            'purchase_price' => $purchase->purchase_price, 'selling_price' => 0, 'attributes' => [],
        ]);
        $purchase->update(['product_id' => $product->id]);
        \App\Models\Inventory::addStock($purchase->shop_id, $product->id, 1);
        // The wallet stays as it is: this credit has already been spent.
        $this->rebuildEntries($purchase->id);
    }

    private function rebuildEntries(int $purchaseId): void
    {
        $purchase = OldMobilePurchase::with('customer')->findOrFail($purchaseId);
        $has = Transaction::where('entity_type', OldMobilePurchase::class)->where('entity_id', $purchase->id)->pluck('category');
        if (!$has->contains('OLD_MOBILE_PURCHASE')) $this->transactions->recordForModel($purchase, $purchase->payableLeg());
        if ($purchase->reservedCredit() > 0 && !$has->contains('OLD_MOBILE_EXCHANGE')) $this->transactions->recordForModel($purchase, $purchase->walletLeg());
    }

    private function removeEntries(string $type, int $id): void
    {
        $class = $type === 'cancelled_bill_entries' ? SaleInvoice::class : OldMobilePurchase::class;
        Transaction::where('entity_type', $class)->where('entity_id', $id)->get()->each->delete();
        if ($class === SaleInvoice::class) {
            Ledger::whereIn('voucher_type', self::SALE_VOUCHERS)->where('voucher_id', $id)->delete();
        }
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    private function liveBillIds()
    {
        return SaleInvoice::where('is_cancelled', false)->select('id');
    }

    /** customer id => entity id */
    private function entityIdsFor(Collection $customerIds): Collection
    {
        return Entity::where('relation_type', Customer::class)->whereIn('relation_id', $customerIds->filter()->unique()->values())->pluck('id', 'relation_id');
    }

    private function day($date): ?string
    {
        return $date ? \Illuminate\Support\Carbon::parse($date)->toDateString() : null;
    }

    private function make(string $type, $id, float $amount, array $data, string $extra = ''): array
    {
        $customer = $data['customer'] ?? null;
        $amount = round($amount, 2);
        return [
            // The amount is part of the key: a case marked fine comes back if it changes.
            'key' => "{$type}:{$id}:{$amount}" . ($extra ? ':' . md5($extra) : ''),
            'type' => $type, 'date' => $data['date'], 'amount' => $amount,
            'customer_id' => $customer?->id, 'customer_name' => $customer?->name ?? $data['customer_name'] ?? null, 'customer_phone' => $customer?->phone,
            'entity_id' => $data['entity_id'] ?? null, 'detail' => $data['detail'], 'refs' => $data['refs'], 'actions' => $data['actions'],
        ];
    }
}
