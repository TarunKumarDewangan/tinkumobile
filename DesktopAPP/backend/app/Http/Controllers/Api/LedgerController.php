<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Ledger;
use App\Models\Entity;
use Illuminate\Support\Facades\DB;
use App\Services\AccountingService;

class LedgerController extends Controller
{
    /**
     * Get the Daybook (All ledger entries for a specific date range)
     */
    public function daybook(Request $request)
    {
        $startDate = $request->query('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->query('end_date', now()->endOfMonth()->toDateString());

        $ledgers = Ledger::with('entity:id,name,type')
            ->whereHas('entity', function($q) {
                $q->where('type', '!=', 'RETAILER');
            })
            ->whereNotIn('voucher_type', ['SALE_FINANCE', 'FINANCE_PENDING'])
            ->whereBetween('date', [$startDate, $endDate])
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc')
            ->get();
        $ledgers = Ledger::foldSaleDiscounts($ledgers);

        $totals = [
            'debit' => $ledgers->sum('debit'),
            'credit' => $ledgers->sum('credit'),
        ];

        // Attach each row's own voucher payment status (how much has actually
        // been paid on that specific invoice as of now, and what's still
        // outstanding) — only meaningful for SALE/PURCHASE voucher rows,
        // which are the only ones with a "grand total" to measure against.
        $saleIds = $ledgers->where('voucher_type', 'SALE')->pluck('voucher_id')->unique()->filter();
        $purchaseIds = $ledgers->where('voucher_type', 'PURCHASE')->pluck('voucher_id')->unique()->filter();

        $sales = \App\Models\SaleInvoice::with('items.product.category')->whereIn('id', $saleIds)->get()->keyBy('id');
        $purchases = \App\Models\PurchaseInvoice::whereIn('id', $purchaseIds)->get()->keyBy('id');
        $dayTransactions = \App\Models\Transaction::whereIn('id',
                $ledgers->whereIn('voucher_type', ['RECEIPT', 'PAYMENT'])->pluck('voucher_id')->unique()->filter())
            ->get(['id', 'payment_mode', 'category'])
            ->keyBy('id');

        $docModes = $this->documentPaymentModes($ledgers);
        $ledgers = $this->groupDaybookByDocument($ledgers);

        foreach ($ledgers as $ledger) {
            if ($ledger->voucher_type === 'SALE' && isset($sales[$ledger->voucher_id])) {
                $this->labelSaleRow($ledger, $sales[$ledger->voucher_id]);
            }
            $this->labelExchangeRow($ledger, $dayTransactions[$ledger->voucher_id] ?? null);
            $this->labelPaymentMode($ledger, $dayTransactions[$ledger->voucher_id] ?? null);
            // a bill/repair/recharge row: how its money came in (or went out), mode by mode
            // only on the document's own charge row (customer side Dr for sales/repairs,
            // supplier side Cr for purchases) — not e.g. a repair's forwarded-shop cost row
            $isChargeRow = in_array($ledger->voucher_type, ['PURCHASE', 'RECHARGE_PURCHASE'], true)
                ? (float) $ledger->credit > 0
                : (float) $ledger->debit > 0;
            $ledger->payment_modes = $isChargeRow ? ($docModes[$ledger->voucher_type . ':' . $ledger->voucher_id] ?? null) : null;
            $paymentReceived = null;
            $balance = null;

            if ($ledger->voucher_type === 'SALE' && ($sale = $sales[$ledger->voucher_id] ?? null)) {
                $financeReceived = $sale->finance_payment_status === 'RECEIVED' ? (float) $sale->finance_amount : 0;
                $paymentReceived = (float) $sale->total_paid + (float) $sale->exchange_paid + $financeReceived;
                $balance = max(0, (float) $sale->grand_total - $paymentReceived);
            } elseif ($ledger->voucher_type === 'PURCHASE' && ($purchase = $purchases[$ledger->voucher_id] ?? null)) {
                $paymentReceived = (float) $purchase->total_paid;
                $balance = max(0, (float) $purchase->grand_total - $paymentReceived);
            }

            $ledger->payment_received = $paymentReceived;
            $ledger->voucher_balance = $balance;
        }

        return response()->json([
            'entries' => $ledgers,
            'totals' => $totals
        ]);
    }

    /**
     * Daybook order: within each day (newest day first), every row that
     * belongs to one document — a sale / purchase bill, repair or recharge,
     * its payments, a finance company's payment, the bank's copy of a
     * payment — sits together: the bill first, then its payments in the
     * order they came. The group with the newest entry is on top. Rows tied
     * to no document stand alone in that same newest-first order. A payment
     * on a later day for an older bill stays on its own day.
     * Each row gets group_key, group_start and group_size for the page.
     */
    private function groupDaybookByDocument($ledgers)
    {
        $txIds = $ledgers->whereIn('voucher_type', ['RECEIPT', 'PAYMENT'])->pluck('voucher_id')->unique()->filter();
        $txs = \App\Models\Transaction::withTrashed()->whereIn('id', $txIds)
            ->get(['id', 'entity_type', 'entity_id', 'mirror_of_transaction_id'])->keyBy('id');
        $originals = \App\Models\Transaction::withTrashed()
            ->whereIn('id', $txs->pluck('mirror_of_transaction_id')->filter()->unique())
            ->get(['id', 'entity_type', 'entity_id'])->keyBy('id');

        $docTypes = [
            'SALE' => \App\Models\SaleInvoice::class, 'PURCHASE' => \App\Models\PurchaseInvoice::class,
            'REPAIR' => \App\Models\RepairRequest::class, 'RECHARGE_SALE' => \App\Models\RechargeSale::class,
            'RECHARGE_PURCHASE' => \App\Models\RechargePurchase::class,
            'PURCHASE_RETURN' => \App\Models\PurchaseReturn::class,
        ];
        $txDocs = [
            'App\\Models\\SaleInvoice' => \App\Models\SaleInvoice::class, 'sale' => \App\Models\SaleInvoice::class,
            'App\\Models\\PurchaseInvoice' => \App\Models\PurchaseInvoice::class, 'purchase' => \App\Models\PurchaseInvoice::class,
            'App\\Models\\RepairRequest' => \App\Models\RepairRequest::class, 'repair' => \App\Models\RepairRequest::class,
            'App\\Models\\RechargeSale' => \App\Models\RechargeSale::class,
            'App\\Models\\RechargePurchase' => \App\Models\RechargePurchase::class,
            'App\\Models\\PurchaseReturn' => \App\Models\PurchaseReturn::class,
        ];

        $keyOf = function ($l) use ($txs, $originals, $docTypes, $txDocs) {
            if (isset($docTypes[$l->voucher_type])) return $docTypes[$l->voucher_type] . ':' . $l->voucher_id;
            $tx = $txs[$l->voucher_id] ?? null;
            if ($tx && $tx->mirror_of_transaction_id && isset($originals[$tx->mirror_of_transaction_id])) {
                $tx = $originals[$tx->mirror_of_transaction_id];
            }
            if ($tx && isset($txDocs[$tx->entity_type]) && $tx->entity_id) return $txDocs[$tx->entity_type] . ':' . $tx->entity_id;
            return 'row:' . $l->id;
        };

        $out = collect();
        foreach ($ledgers->groupBy(fn($l) => $l->date?->format('Y-m-d'))->sortKeysDesc() as $dayRows) {
            $groups = $dayRows->groupBy($keyOf)
                ->sortByDesc(fn($g) => $g->max('id'));
            foreach ($groups as $key => $g) {
                $g = $g->sortBy(fn($l) => [isset($docTypes[$l->voucher_type]) ? 0 : 1, $l->id])->values();
                foreach ($g as $i => $l) {
                    $l->group_key = $key;
                    $l->group_start = $i === 0;
                    $l->group_size = $g->count();
                    $out->push($l);
                }
            }
        }
        return $out->values();
    }

    /**
     * For Daybook rows that are documents (sale / purchase bill, repair,
     * recharge), the payments made against each one, totalled per payment
     * mode: ["SALE:12" => [['mode' => 'CASH', 'amount' => 10000], ...]].
     * Money in the document's own direction counts +, the other way (refund) −.
     * Exchange credit shows as EXCHANGE; pay-later (PAYABLE) and the auto-posted
     * bank copies aren't payments and are skipped. A document with no payment
     * gets an empty list.
     */
    private function documentPaymentModes($ledgers): array
    {
        $docs = [
            // voucher type => [transaction entity_type values, direction of its payments]
            'SALE'              => [[\App\Models\SaleInvoice::class, 'sale'], 'IN'],
            'REPAIR'            => [[\App\Models\RepairRequest::class, 'repair'], 'IN'],
            'RECHARGE_SALE'     => [[\App\Models\RechargeSale::class], 'IN'],
            'PURCHASE'          => [[\App\Models\PurchaseInvoice::class, 'purchase'], 'OUT'],
            'RECHARGE_PURCHASE' => [[\App\Models\RechargePurchase::class], 'OUT'],
            'PURCHASE_RETURN'   => [[\App\Models\PurchaseReturn::class], 'IN'],
        ];
        $result = [];
        foreach ($docs as $vType => [$entityTypes, $direction]) {
            $ids = $ledgers->where('voucher_type', $vType)->pluck('voucher_id')->unique()->filter()->values();
            if ($ids->isEmpty()) continue;
            foreach ($ids as $id) $result["{$vType}:{$id}"] = [];

            $txs = \App\Models\Transaction::whereIn('entity_type', $entityTypes)
                ->whereIn('entity_id', $ids)
                ->whereNull('mirror_of_transaction_id')
                ->get(['entity_id', 'type', 'amount', 'payment_mode', 'category']);

            foreach ($txs->groupBy('entity_id') as $docId => $list) {
                $byMode = [];
                foreach ($list as $tx) {
                    $mode = strtoupper(trim((string) $tx->payment_mode));
                    if ($mode === 'PAYABLE') continue;
                    if (\App\Models\Transaction::isExchangeEntry($tx->payment_mode, $tx->category)) $mode = 'EXCHANGE';
                    if ($mode === '') $mode = 'CASH';
                    $sign = strtoupper((string) $tx->type) === $direction ? 1 : -1;
                    $byMode[$mode] = ($byMode[$mode] ?? 0) + $sign * (float) $tx->amount;
                }
                $result["{$vType}:{$docId}"] = $byMode;
            }

            // A sale can also be paid by an old-mobile exchange (saved on the
            // bill as exchange_paid, not always as a transaction) and by a
            // finance company — same parts as the Payment Received column.
            // Whatever the bill says was paid beyond the payments found (e.g. a
            // ledger settlement applied to it by Reconcile) shows as ADJUSTED,
            // so the chips always add up to the Payment Received column.
            if ($vType === 'SALE') {
                $bills = \App\Models\SaleInvoice::whereIn('id', $ids)
                    ->get(['id', 'total_paid', 'exchange_paid', 'finance_amount', 'finance_payment_status']);
                foreach ($bills as $bill) {
                    $m = $result["SALE:{$bill->id}"] ?: [];
                    $exchange = (float) $bill->exchange_paid;
                    if ($exchange > ($m['EXCHANGE'] ?? 0)) $m['EXCHANGE'] = $exchange;
                    $finance = $bill->finance_payment_status === 'RECEIVED' ? (float) $bill->finance_amount : 0.0;
                    if ($finance > ($m['FINANCE'] ?? 0)) $m['FINANCE'] = $finance;
                    $gap = ((float) $bill->total_paid + $exchange + $finance) - array_sum($m);
                    if ($gap > 0.004) $m['ADJUSTED'] = $gap;
                    $result["SALE:{$bill->id}"] = $m;
                }
            } elseif ($vType === 'PURCHASE') {
                foreach (\App\Models\PurchaseInvoice::whereIn('id', $ids)->get(['id', 'total_paid']) as $bill) {
                    $m = $result["PURCHASE:{$bill->id}"] ?: [];
                    $gap = (float) $bill->total_paid - array_sum($m);
                    if ($gap > 0.004) $m['ADJUSTED'] = $gap;
                    $result["PURCHASE:{$bill->id}"] = $m;
                }
            } elseif ($vType === 'PURCHASE_RETURN') {
                // What the supplier didn't pay back was settled in their account.
                foreach (\App\Models\PurchaseReturn::whereIn('id', $ids)->get(['id', 'total_amount']) as $ret) {
                    $m = $result["PURCHASE_RETURN:{$ret->id}"] ?: [];
                    $gap = (float) $ret->total_amount - array_sum($m);
                    if ($gap > 0.004) $m['ADJUSTED'] = $gap;
                    $result["PURCHASE_RETURN:{$ret->id}"] = $m;
                }
            }
        }

        return array_map(fn($byMode) => collect($byMode)
            ->filter(fn($amt) => abs($amt) > 0.004)
            ->map(fn($amt, $mode) => ['mode' => $mode, 'amount' => round($amt, 2)])
            ->values()->all(), $result);
    }

    /**
     * Sale rows say what kind of phone was sold: NEW_MOBILE_SALE,
     * OLD_MOBILE_SALE (2nd hand) or both. Bills with no phone keep "SALE".
     */
    private function labelSaleRow($ledger, $invoice): void
    {
        $slugs = $invoice->items
            ->map(fn ($it) => strtolower(optional(optional($it->product)->category)->slug ?? ''))
            ->unique();
        $new = $slugs->contains('mobile-new');
        $old = $slugs->contains('mobile-old');
        if ($new && $old) $ledger->display_type = 'NEW_AND_OLD_MOBILE_SALE';
        elseif ($new) $ledger->display_type = 'NEW_MOBILE_SALE';
        elseif ($old) $ledger->display_type = 'OLD_MOBILE_SALE';
    }

    /**
     * Exchange-credit rows (old-mobile trade-in credit, or wallet credit spent
     * on a sale) are stored as RECEIPT/PAYMENT so View/Edit/Delete keep
     * targeting the Transaction — but they aren't cash. Expose display_type
     * EXCHANGE and fix the "Cash Paid/Received" wording on rows posted before
     * the narration itself was changed.
     */
    private function labelExchangeRow($ledger, $tx): void
    {
        if (!$tx || !in_array($ledger->voucher_type, ['RECEIPT', 'PAYMENT'], true)) return;
        if (!\App\Models\Transaction::isExchangeEntry($tx->payment_mode, $tx->category)) return;

        // PAYMENT = credit handed to the customer (parked in their wallet);
        // RECEIPT = that credit spent on a bill.
        $ledger->display_type = $tx->category === 'EXCHANGE_CREDIT_CORRECTION' ? 'EXCHANGE_CREDIT_CORRECTION' : ($ledger->voucher_type === 'PAYMENT' ? 'EXCHANGE_CREDIT_GIVEN' : 'EXCHANGE_CREDIT_USED');
        $ledger->particulars = preg_replace('/^(Cash Paid|Cash Received)(?= - |$)/', 'Exchange Credit', (string) $ledger->particulars);
    }

    /**
     * Money rows (RECEIPT/PAYMENT) say how the money moved: `payment_mode` is
     * exposed for the Mode column, and the narration names it — "Received via
     * UPI - …" / "Paid via SBI BANK - …" instead of always "Cash Received/Paid".
     * Cash rows keep their "Cash Received/Paid" wording. Exchange credit and
     * pay-later (PAYABLE) entries aren't a money movement, so they're left as is.
     */
    private function labelPaymentMode($ledger, $tx): void
    {
        if (!$tx || !in_array($ledger->voucher_type, ['RECEIPT', 'PAYMENT'], true)) return;
        $mode = strtoupper(trim((string) $tx->payment_mode));
        if ($mode === '') return;
        if ($mode === 'PAYABLE') {
            // a 2nd-hand phone bought from this party: no money moved, so not a "RECEIPT"
            if ($tx->category === 'OLD_MOBILE_PURCHASE') $ledger->display_type = 'OLD_MOBILE_PURCHASE';
            // pay-later entry: no money moved (older rows still say "Cash Received/Paid")
            $ledger->particulars = preg_replace('/^Cash (Received|Paid)(?= - |$)/', 'Purchase Recorded (Payable)', (string) $ledger->particulars);
            return;
        }
        if (\App\Models\Transaction::isExchangeEntry($tx->payment_mode, $tx->category)) return;

        $ledger->payment_mode = $mode;
        if ($mode === 'CASH') return;
        $ledger->particulars = preg_replace_callback(
            '/^Cash (Received|Paid)(?= - |$)/',
            fn ($m) => "{$m[1]} via {$mode}",
            (string) $ledger->particulars
        );
    }

    /**
     * Simple view of an exchange deal (display only, nothing is saved). Credit
     * a 2nd hand purchase put in the wallet ("given", Dr) and the same credit
     * spent on a bill ("used", Cr) cancel out, so both are dropped and the
     * purchase row says which bill used it. Equal amounts leave both sides, so
     * the closing balance never changes. Credit not spent yet keeps its row.
     *
     * Which bill used which phone's credit isn't stored: oldest credit is
     * taken as spent first, over the whole history, so a date filter can't
     * change the answer. A pair is only folded when all its rows are in view.
     */
    private function foldExchangeRows($ledgers, $transactions, $entityId)
    {
        $purchaseClass = \App\Models\OldMobilePurchase::class;
        $history = \App\Models\Transaction::whereIn('category', ['OLD_MOBILE_EXCHANGE', 'EXCHANGE_CREDIT_APPLIED'])
            ->whereIn('id', Ledger::where('entity_id', $entityId)
                ->whereIn('voucher_type', ['RECEIPT', 'PAYMENT'])->select('voucher_id'))
            ->orderBy('transaction_date')->orderBy('id')
            ->get(['id', 'category', 'amount', 'entity_type', 'entity_id']);

        // Only Reserve mode puts credit in the wallet (old Adjust-mode
        // purchases can carry a stray "given" row — see exchangeCreditIssues).
        $reserve = \App\Models\OldMobilePurchase::where('exchange_credit_mode', 'reserve')
            ->whereIn('id', $history->where('entity_type', $purchaseClass)->pluck('entity_id'))
            ->pluck('id')->flip();
        $given = $history->filter(fn ($t) => $t->category === 'OLD_MOBILE_EXCHANGE'
            && $t->entity_type === $purchaseClass && $reserve->has($t->entity_id))->values();
        $used = $history->where('category', 'EXCHANGE_CREDIT_APPLIED')->values();
        $invoiceNos = \App\Models\SaleInvoice::whereIn('id', $used->pluck('entity_id')->filter())->pluck('invoice_no', 'id');

        $rowOf = [];      // transaction id => its row in view
        $purchaseRow = []; // old mobile purchase id => its row in view
        foreach ($ledgers as $ledger) {
            if (!in_array($ledger->voucher_type, ['RECEIPT', 'PAYMENT'], true)) continue;
            $tx = $transactions[$ledger->voucher_id] ?? null;
            if (!$tx) continue;
            $rowOf[$tx->id] = $ledger;
            if ($tx->category === 'OLD_MOBILE_PURCHASE' && $tx->entity_type === $purchaseClass) {
                $purchaseRow[$tx->entity_id] = $ledger;
                $ledger->particulars = preg_replace('/^.*?Old mobile purchase \(payable\): /', 'Old mobile purchase: ', (string) $ledger->particulars);
            }
        }

        $notes = [];
        $g = 0;
        $givenLeft = $given->map(fn ($t) => (float) $t->amount)->all();
        foreach ($used as $u) {
            $left = (float) $u->amount;
            while ($left > 0.004 && $g < count($givenLeft)) {
                $part = round(min($left, $givenLeft[$g]), 2);
                $giver = $given[$g];
                $givenRow = $rowOf[$giver->id] ?? null;
                $usedRow = $rowOf[$u->id] ?? null;
                if ($givenRow && $usedRow && isset($purchaseRow[$giver->entity_id])) {
                    $givenRow->debit = round((float) $givenRow->debit - $part, 2);
                    $usedRow->credit = round((float) $usedRow->credit - $part, 2);
                    $invoiceNo = $invoiceNos[$u->entity_id] ?? null;
                    $notes[$giver->entity_id][] = '₹' . number_format($part, fmod($part, 1.0) ? 2 : 0) . ' credit used' . ($invoiceNo ? " in Invoice #{$invoiceNo}" : '');
                }
                $left = round($left - $part, 2);
                $givenLeft[$g] = round($givenLeft[$g] - $part, 2);
                if ($givenLeft[$g] <= 0.004) $g++;
            }
        }
        foreach ($notes as $purchaseId => $lines) {
            $purchaseRow[$purchaseId]->particulars .= ' · ' . implode(', ', $lines);
        }

        $exchangeIds = $given->pluck('id')->merge($used->pluck('id'))->flip();
        return $ledgers->reject(fn ($l) => in_array($l->voucher_type, ['RECEIPT', 'PAYMENT'], true)
            && $exchangeIds->has($l->voucher_id)
            && abs((float) $l->debit) < 0.005 && abs((float) $l->credit) < 0.005)->values();
    }

    /**
     * Get the Ledger Statement for a specific Entity
     */
    public function statement(Request $request, $entityId)
    {
        $entity = Entity::findOrFail($entityId);

        // Bank/Card/UPI/Cash-Counter entities are asset (cash-holding) accounts,
        // not parties — money IN increases the balance instead of reducing
        // "what they owe us", so both the opening balance and the running
        // total below need the opposite sign convention from a normal party.
        $isAssetAccount = Entity::isAssetType($entity->type);

        $startDate = $request->query('start_date'); // null = all time
        $endDate = $request->query('end_date');

        // Calculate opening balance up to start_date
        $accounting = app(AccountingService::class);
        if ($isAssetAccount) {
            $openingBalance = (float) $entity->opening_balance;
            if ($startDate) {
                $priorMovements = Ledger::where('entity_id', $entityId)
                    ->where('date', '<', $startDate)
                    ->selectRaw('SUM(debit) as dr, SUM(credit) as cr')
                    ->first();
                $openingBalance += (float) ($priorMovements->cr ?? 0) - (float) ($priorMovements->dr ?? 0);
            }
        } else {
            $openingBalance = $startDate
                ? $accounting->getClosingBalance($entity, date('Y-m-d', strtotime($startDate . ' - 1 day')))
                : (($entity->balance_type === 'RECEIVABLE' ? 1 : -1) * (float)$entity->opening_balance);
        }

        $query = Ledger::where('entity_id', $entityId);
        if ($startDate) $query->where('date', '>=', $startDate);
        if ($endDate)   $query->where('date', '<=', $endDate);
        $ledgers = $query->orderBy('date', 'asc')
            ->orderBy('debit', 'desc')
            ->orderBy('id', 'asc')
            ->get();
        $ledgers = Ledger::foldSaleDiscounts($ledgers);

        // Preload associated sale invoices, purchase invoices, and transactions to determine mobile category relevance
        $saleInvoiceIds = [];
        $purchaseInvoiceIds = [];
        $transactionIds = [];
        foreach ($ledgers as $ledger) {
            if ($ledger->voucher_type === 'SALE' || $ledger->voucher_type === 'SALE_FINANCE') {
                $saleInvoiceIds[] = $ledger->voucher_id;
            } elseif ($ledger->voucher_type === 'PURCHASE') {
                $purchaseInvoiceIds[] = $ledger->voucher_id;
            } elseif ($ledger->voucher_type === 'RECEIPT' || $ledger->voucher_type === 'PAYMENT') {
                $transactionIds[] = $ledger->voucher_id;
            }
        }
        
        $saleInvoices = \App\Models\SaleInvoice::whereIn('id', array_unique(array_filter($saleInvoiceIds)))
            ->with('items.product.category')
            ->get()
            ->keyBy('id');
            
        $purchaseInvoices = \App\Models\PurchaseInvoice::whereIn('id', array_unique(array_filter($purchaseInvoiceIds)))
            ->with('items.product.category')
            ->get()
            ->keyBy('id');
            
        $transactions = \App\Models\Transaction::whereIn('id', array_unique(array_filter($transactionIds)))
            ->get()
            ->keyBy('id');

        // Within a day, show things in the order they happened: each row is
        // grouped with the document it belongs to (sale invoice, purchase
        // invoice, old-mobile purchase, repair...), groups are ordered by when
        // that document was recorded, and inside a group the document's own
        // charge comes first, then its settlements. The debit-first tiebreak
        // above can't do this — it interleaves separate documents by amount,
        // and puts an old-mobile purchase (a credit) below its own
        // cash/exchange settlements (debits).
        $documentOf = function ($ledger) use ($transactions) {
            switch ($ledger->voucher_type) {
                case 'SALE':
                case 'SALE_FINANCE':
                case 'FINANCE_PENDING':
                case 'SHOP_FINANCE_INTEREST':
                case 'SHOP_FINANCE_PROCESSING_FEE':
                    return [\App\Models\SaleInvoice::class, $ledger->voucher_id];
                case 'PURCHASE':
                    return [\App\Models\PurchaseInvoice::class, $ledger->voucher_id];
                case 'REPAIR':
                    return [\App\Models\RepairRequest::class, $ledger->voucher_id];
                case 'RECHARGE_SALE':
                    return [\App\Models\RechargeSale::class, $ledger->voucher_id];
                case 'RECHARGE_PURCHASE':
                    return [\App\Models\RechargePurchase::class, $ledger->voucher_id];
                case 'PURCHASE_RETURN':
                    return [\App\Models\PurchaseReturn::class, $ledger->voucher_id];
                case 'RECEIPT':
                case 'PAYMENT':
                    $tx = $transactions[$ledger->voucher_id] ?? null;
                    if ($tx && $tx->entity_type && $tx->entity_id) {
                        return [$tx->entity_type, $tx->entity_id];
                    }
            }
            return null;
        };

        // Stable across edits (unlike ledger row ids, which change whenever a
        // document's entries are deleted and re-posted).
        $documentRecordedAt = [];
        foreach ($ledgers->map($documentOf)->filter()->groupBy(0) as $class => $docs) {
            if (!class_exists($class)) continue;
            $docQuery = $class::query();
            if (in_array(\Illuminate\Database\Eloquent\SoftDeletes::class, class_uses_recursive($class))) {
                $docQuery->withTrashed();
            }
            foreach ($docQuery->whereIn('id', $docs->pluck(1)->unique())->pluck('created_at', 'id') as $docId => $createdAt) {
                $documentRecordedAt["{$class}:{$docId}"] = (string) $createdAt;
            }
        }

        $ledgers = $ledgers->values()->sortBy(function ($ledger, $index) use ($transactions, $documentOf, $documentRecordedAt) {
            $doc = $documentOf($ledger);
            $groupKey = $doc ? "{$doc[0]}:{$doc[1]}" : "Ledger:{$ledger->id}";
            $groupRecordedAt = $documentRecordedAt[$groupKey] ?? (string) $ledger->created_at;

            $category = in_array($ledger->voucher_type, ['RECEIPT', 'PAYMENT'])
                ? ($transactions[$ledger->voucher_id]->category ?? null)
                : null;
            $rank = match (true) {
                in_array($ledger->voucher_type, ['SALE', 'PURCHASE', 'PURCHASE_RETURN', 'REPAIR', 'FINANCE_PENDING', 'RECHARGE_SALE', 'RECHARGE_PURCHASE']),
                $category === 'OLD_MOBILE_PURCHASE'          => 0,
                $category === 'OLD_MOBILE_PURCHASE_PAYMENT'  => 1,
                $category === 'OLD_MOBILE_EXCHANGE'          => 2,
                default                                      => 3,
            };

            // $index (the SQL order) keeps the existing debit-first order for
            // everything else within a group.
            return implode('|', [$ledger->date?->format('Y-m-d'), $groupRecordedAt, $groupKey, $rank, sprintf('%010d', $index)]);
        })->values();

        if ($request->boolean('simple') && !$isAssetAccount) {
            $ledgers = $this->foldExchangeRows($ledgers, $transactions, $entityId);
        }

        // Calculate running balances
        $runningBalance = $openingBalance;
        $statement = [];
        
        foreach ($ledgers as $ledger) {
            $vType = $ledger->voucher_type;
            $vId = $ledger->voucher_id;

            // Skip RECEIPT/PAYMENT entries whose transaction was soft-deleted (orphaned ledger rows)
            if (($vType === 'RECEIPT' || $vType === 'PAYMENT') && !isset($transactions[$vId])) {
                continue;
            }

            $runningBalance += $isAssetAccount
                ? ($ledger->credit - $ledger->debit)
                : ($ledger->debit - $ledger->credit);
            $ledger->running_balance = $runningBalance;

            $isNonMobile = false;
            $productNames = null;
            $breakdown = null;

            if ($vType === 'SALE' && isset($saleInvoices[$vId])) {
                $breakdown = $this->invoiceBreakdown($saleInvoices[$vId], true);
            } elseif ($vType === 'PURCHASE' && isset($purchaseInvoices[$vId])) {
                $breakdown = $this->invoiceBreakdown($purchaseInvoices[$vId], false);
            }

            if ($vType === 'SALE' || $vType === 'SALE_FINANCE') {
                $invoice = $saleInvoices[$vId] ?? null;
                if ($invoice && $vType === 'SALE') $this->labelSaleRow($ledger, $invoice);
                if ($invoice) {
                    $hasMobileItem = false;
                    foreach ($invoice->items as $item) {
                        $slug = strtolower(optional(optional($item->product)->category)->slug ?? '');
                        if ($slug === 'mobile-new' || $slug === 'mobile-old') {
                            $hasMobileItem = true;
                            break;
                        }
                    }
                    if (!$hasMobileItem) {
                        $isNonMobile = true;
                    }
                    $productNames = $invoice->items
                        ->map(fn($it) => ($it->product->name ?? 'Unknown') . ($it->quantity > 1 ? " (x{$it->quantity})" : ''))
                        ->implode(', ');
                }
            } elseif ($vType === 'PURCHASE') {
                $invoice = $purchaseInvoices[$vId] ?? null;
                if ($invoice) {
                    $hasMobileItem = false;
                    foreach ($invoice->items as $item) {
                        $slug = strtolower(optional(optional($item->product)->category)->slug ?? '');
                        if ($slug === 'mobile-new' || $slug === 'mobile-old') {
                            $hasMobileItem = true;
                            break;
                        }
                    }
                    if (!$hasMobileItem) {
                        $isNonMobile = true;
                    }
                    $productNames = $invoice->items
                        ->map(fn($it) => ($it->product->name ?? 'Unknown') . ($it->quantity > 1 ? " (x{$it->quantity})" : ''))
                        ->implode(', ');
                }
            } elseif ($vType === 'REPAIR' || $vType === 'RECHARGE_SALE' || $vType === 'RECHARGE_PURCHASE') {
                $isNonMobile = true;
            } elseif ($vType === 'RECEIPT' || $vType === 'PAYMENT') {
                $tx = $transactions[$vId] ?? null;
                if ($tx) {
                    $txCategory = $tx->category;
                    $txType = $tx->entity_type;
                    $txRefId = $tx->entity_id;

                    $nonMobileCategories = ['RECHARGE_SALE', 'RECHARGE_PURCHASE', 'ACCESSORY_SALE', 'ACCESSORY_PURCHASE', 'SIM_SALE', 'SIM_PURCHASE', 'REPAIR'];
                    if (in_array($txCategory, $nonMobileCategories)) {
                        $isNonMobile = true;
                    } elseif (($txType === 'App\Models\SaleInvoice' || $txType === 'sale') && $txRefId) {
                        $invoice = \App\Models\SaleInvoice::with('items.product.category')->find($txRefId);
                        if ($invoice) {
                            $hasMobileItem = false;
                            foreach ($invoice->items as $item) {
                                $slug = strtolower(optional(optional($item->product)->category)->slug ?? '');
                                if ($slug === 'mobile-new' || $slug === 'mobile-old') {
                                    $hasMobileItem = true;
                                    break;
                                }
                            }
                            if (!$hasMobileItem) {
                                $isNonMobile = true;
                            }
                            $productNames = $invoice->items
                                ->map(fn($it) => ($it->product->name ?? 'Unknown') . ($it->quantity > 1 ? " (x{$it->quantity})" : ''))
                                ->implode(', ');
                        }
                    } elseif (($txType === 'App\Models\PurchaseInvoice' || $txType === 'purchase') && $txRefId) {
                        $invoice = \App\Models\PurchaseInvoice::with('items.product.category')->find($txRefId);
                        if ($invoice) {
                            $hasMobileItem = false;
                            foreach ($invoice->items as $item) {
                                $slug = strtolower(optional(optional($item->product)->category)->slug ?? '');
                                if ($slug === 'mobile-new' || $slug === 'mobile-old') {
                                    $hasMobileItem = true;
                                    break;
                                }
                            }
                            if (!$hasMobileItem) {
                                $isNonMobile = true;
                            }
                            $productNames = $invoice->items
                                ->map(fn($it) => ($it->product->name ?? 'Unknown') . ($it->quantity > 1 ? " (x{$it->quantity})" : ''))
                                ->implode(', ');
                        }
                    }
                }
            }
            $ledger->is_non_mobile = $isNonMobile;
            $ledger->product_names = $productNames ?: null;
            $ledger->breakdown = $breakdown;
            $this->labelExchangeRow($ledger, $transactions[$vId] ?? null);
            $this->labelPaymentMode($ledger, $transactions[$vId] ?? null);
            $statement[] = $ledger;
        }

        $entity->setAttribute('is_asset_account', $isAssetAccount);

        // Reserved exchange credit lives on the Customer record itself, not the
        // ledger — surface it here so the Entity Ledger page can show what's
        // separately reserved (see also EntityLedgerController::show, used by
        // the Sale form's own credit lookup).
        if ($entity->relation_type === \App\Models\Customer::class && $entity->relation_id) {
            $customer = \App\Models\Customer::find($entity->relation_id);
            $entity->setAttribute('exchange_credit_balance', (float) ($customer->exchange_credit_balance ?? 0));
        }

        return response()->json([
            'entity' => $entity,
            'opening_balance' => $openingBalance,
            'closing_balance' => $runningBalance,
            'entries' => $statement
        ]);
    }

    /**
     * Item-by-item makeup of an invoice's ledger charge (grand_total), for the
     * ledger narration's hover breakdown. Sale prices are GST-inclusive, so GST
     * is shown as "included", not added; purchase prices are ex-GST, so it's
     * added. The final adjustment is whatever makes the lines sum to exactly
     * grand_total — normally just the round-off.
     */
    private function invoiceBreakdown($invoice, bool $isSale): array
    {
        $items = $invoice->items->map(fn ($it) => [
            'name'   => $it->product->name ?? 'Unknown',
            'specs'  => trim(collect([$it->ram, $it->storage])->filter()->implode('/') . ($it->color ? ' · ' . $it->color : ''), ' ·'),
            'imei'   => $it->imei ?: null,
            'qty'    => (int) $it->quantity,
            'rate'   => (float) $it->unit_price,
            'amount' => round((float) $it->quantity * (float) $it->unit_price, 2),
        ])->values();

        $gst = round((float) $invoice->cgst_amount + (float) $invoice->sgst_amount, 2);
        $running = $items->sum('amount');
        $lines = [];

        if (!$isSale && $gst > 0) {
            $lines[] = ['label' => 'GST', 'amount' => $gst];
            $running += $gst;
        }
        if ((float) $invoice->discount > 0) {
            $lines[] = ['label' => 'Discount', 'amount' => -(float) $invoice->discount];
            $running -= (float) $invoice->discount;
        }
        if ($invoice->is_cash_discount_on_bill && (float) $invoice->cash_discount > 0) {
            $lines[] = ['label' => 'Cash discount', 'amount' => -(float) $invoice->cash_discount];
            $running -= (float) $invoice->cash_discount;
        }
        $adjustment = round((float) $invoice->grand_total - $running, 2);
        if (abs($adjustment) >= 0.01) {
            $lines[] = ['label' => abs($adjustment) <= 1 ? 'Round off' : 'Adjustment', 'amount' => $adjustment];
        }

        return [
            'invoice_no'   => $invoice->invoice_no,
            'items'        => $items,
            'lines'        => $lines,
            'gst_included' => $isSale && $gst > 0 ? $gst : null,
            'total'        => (float) $invoice->grand_total,
        ];
    }

    /**
     * Get entity balances (Entity Manager / Report)
     */
    public function entityBalances(Request $request)
    {
        $query = $request->query('q');
        $type = $request->query('type');
        
        $entities = Entity::query();
        if ($query) {
            $entities->where(function($q) use ($query) {
                $q->where('name', 'like', "%{$query}%")
                  ->orWhere('phone', 'like', "%{$query}%");
            });
        }
        if ($type) {
            $entities->where('type', $type);
        } else {
            $entities->where('type', '!=', 'RETAILER');
        }

        $entities = $entities->get();

        // Bulk load all ledgers for the fetched entities to avoid N+1 query issues
        $entityIds = $entities->pluck('id');
        $ledgers = Ledger::foldSaleDiscounts(Ledger::whereIn('entity_id', $entityIds)->get());
        
        // Find transactions linked to RECEIPTS or PAYMENTS to check their target model type
        $transactionIds = $ledgers->whereIn('voucher_type', ['RECEIPT', 'PAYMENT'])->pluck('voucher_id')->unique();
        $transactions = \App\Models\Transaction::whereIn('id', $transactionIds)->get(['id', 'entity_type', 'entity_id', 'category']);
        $transactionMap = $transactions->pluck('entity_type', 'id')->toArray();
        $transactionCategoryMap = $transactions->pluck('category', 'id')->toArray();
        $transactionEntityIdMap = $transactions->pluck('entity_id', 'id')->toArray();

        // Find sale invoices and purchase invoices linked to ledgers to resolve product categories
        $saleInvoiceIds = collect();
        $purchaseInvoiceIds = collect();

        foreach ($ledgers as $ledger) {
            if ($ledger->voucher_type === 'SALE' || $ledger->voucher_type === 'SALE_FINANCE') {
                $saleInvoiceIds->push($ledger->voucher_id);
            } elseif ($ledger->voucher_type === 'PURCHASE') {
                $purchaseInvoiceIds->push($ledger->voucher_id);
            } elseif ($ledger->voucher_type === 'RECEIPT' || $ledger->voucher_type === 'PAYMENT') {
                $txId = $ledger->voucher_id;
                $txType = $transactionMap[$txId] ?? null;
                $txRefId = $transactionEntityIdMap[$txId] ?? null;
                if (($txType === 'App\Models\SaleInvoice' || $txType === 'sale') && $txRefId) {
                    $saleInvoiceIds->push($txRefId);
                } elseif (($txType === 'App\Models\PurchaseInvoice' || $txType === 'purchase') && $txRefId) {
                    $purchaseInvoiceIds->push($txRefId);
                }
            }
        }

        $saleInvoiceIds = $saleInvoiceIds->unique()->filter()->toArray();
        $purchaseInvoiceIds = $purchaseInvoiceIds->unique()->filter()->toArray();

        $saleInvoices = \App\Models\SaleInvoice::whereIn('id', $saleInvoiceIds)
            ->with('items.product.category')
            ->get()
            ->keyBy('id');

        $purchaseInvoices = \App\Models\PurchaseInvoice::whereIn('id', $purchaseInvoiceIds)
            ->with('items.product.category')
            ->get()
            ->keyBy('id');

        // getClosingBalance() runs its own SUM(debit)/SUM(credit) query per
        // entity — fine for a single-entity Ledger view, but an N+1 disaster
        // here where every entity on the page ran it separately (hundreds of
        // queries for a business with hundreds of customers/suppliers). One
        // grouped query up front replaces all of them.
        $closingTotals = Ledger::whereIn('entity_id', $entityIds)
            ->selectRaw('entity_id, SUM(debit) as dr, SUM(credit) as cr')
            ->groupBy('entity_id')
            ->get()
            ->keyBy('entity_id');

        // Same class of problem as getClosingBalance() above, one level down:
        // $ledgers->where('entity_id', $entity->id) used to re-scan the
        // ENTIRE ledgers collection for every single entity (O(entities x
        // ledger rows) in PHP, not SQL — so it never showed up as extra
        // network requests, just a slow response). Grouping once turns
        // every entity's lookup into an O(1) array access instead.
        $ledgersByEntity = $ledgers->groupBy('entity_id');

        $results = $entities->map(function ($entity) use ($ledgersByEntity, $transactionMap, $transactionCategoryMap, $transactionEntityIdMap, $saleInvoices, $purchaseInvoices, $closingTotals) {
            $openingSigned = ($entity->balance_type === 'RECEIVABLE' ? 1 : -1) * (float) $entity->opening_balance;
            $closingTotal = $closingTotals->get($entity->id);
            $closing = $openingSigned + ((float) ($closingTotal->dr ?? 0) - (float) ($closingTotal->cr ?? 0));
            
            $entityLedgers = $ledgersByEntity->get($entity->id, collect());

            // Bank/Card/UPI entities are asset (cash-holding) accounts, not
            // parties — money IN increases the balance instead of reducing
            // "what they owe us", and none of the sales/purchase/repair
            // category splitting below applies to them.
            if (\App\Models\Entity::isAssetType($entity->type)) {
                $totalIn = 0.0;
                $totalOut = 0.0;
                foreach ($entityLedgers as $ledger) {
                    // RECEIPT/PAYMENT rows: credit = money IN, debit = money OUT (see Transaction::getLedgerData()).
                    $totalIn += (float)$ledger->credit;
                    $totalOut += (float)$ledger->debit;
                }
                $assetNet = (float)$entity->opening_balance + $totalIn - $totalOut;

                return [
                    'id' => $entity->id,
                    'name' => $entity->name,
                    'phone' => $entity->phone,
                    'type' => $entity->type,
                    'opening_balance' => $entity->opening_balance,
                    'balance_type' => $entity->balance_type,
                    'net_balance' => $assetNet,
                    'sales_balance' => 0.0,
                    'purchase_balance' => 0.0,
                    'repairs_balance' => 0.0,
                    'works_balance' => $assetNet,
                    'sub_balances' => [
                        'NEW_MOBILE_SALE' => 0.0, 'NEW_MOBILE_PURCHASE' => 0.0,
                        'OLD_MOBILE_SALE' => 0.0, 'OLD_MOBILE_PURCHASE' => 0.0,
                        'RECHARGE_SALE' => 0.0, 'RECHARGE_PURCHASE' => 0.0,
                        'ACCESSORY_SALE' => 0.0, 'ACCESSORY_PURCHASE' => 0.0,
                        'SIM_SALE' => 0.0, 'SIM_PURCHASE' => 0.0,
                        'REPAIR' => 0.0, 'OTHER' => 0.0,
                    ],
                    'has_mobile' => false,
                    'is_asset_account' => true,
                ];
            }

            $salesBalance = 0.0;
            $repairsBalance = 0.0;
            $purchaseBalance = 0.0;
            $worksBalance = 0.0;

            $subBalances = [
                'NEW_MOBILE_SALE' => 0.0,
                'NEW_MOBILE_PURCHASE' => 0.0,
                'OLD_MOBILE_SALE' => 0.0,
                'OLD_MOBILE_PURCHASE' => 0.0,
                'RECHARGE_SALE' => 0.0,
                'RECHARGE_PURCHASE' => 0.0,
                'ACCESSORY_SALE' => 0.0,
                'ACCESSORY_PURCHASE' => 0.0,
                'SIM_SALE' => 0.0,
                'SIM_PURCHASE' => 0.0,
                'REPAIR' => 0.0,
                'OTHER' => 0.0,
            ];
            
            $hasMobile = false;
            $opBal = ($entity->balance_type === 'RECEIVABLE' ? 1 : -1) * (float)$entity->opening_balance;
            if ($entity->type === 'CUSTOMER' || $entity->type === 'SHOP_CUSTOMER') {
                $salesBalance += $opBal;
                $subBalances['NEW_MOBILE_SALE'] += $opBal;
                if ($entity->opening_balance > 0) {
                    $hasMobile = true;
                }
            } elseif ($entity->type === 'RECHARGE_DISTRIBUTOR') {
                $purchaseBalance += $opBal;
                $subBalances['RECHARGE_PURCHASE'] += $opBal;
            } elseif ($entity->type === 'SUPPLIER' || $entity->type === 'DISTRIBUTOR') {
                $purchaseBalance += $opBal;
                $subBalances['NEW_MOBILE_PURCHASE'] += $opBal;
                if ($entity->opening_balance > 0) {
                    $hasMobile = true;
                }
            } else {
                $worksBalance += $opBal;
                $subBalances['OTHER'] += $opBal;
            }
            
            foreach ($entityLedgers as $ledger) {
                $vType = $ledger->voucher_type;
                $vId = $ledger->voucher_id;
                $movement = (float)$ledger->debit - (float)$ledger->credit;
                
                if ($vType === 'SALE' || $vType === 'SALE_FINANCE') {
                    $salesBalance += $movement;
                    $invoice = $saleInvoices[$vId] ?? null;
                    if ($invoice) {
                        $totalItemsVal = $invoice->items->sum('total');
                        if ($totalItemsVal > 0) {
                            foreach ($invoice->items as $item) {
                                $categorySlug = strtolower(optional(optional($item->product)->category)->slug ?? '');
                                $itemRatio = $item->total / $totalItemsVal;
                                $itemShare = $movement * $itemRatio;
                                
                                $mappedCategory = 'NEW_MOBILE_SALE';
                                if ($categorySlug === 'mobile-new') {
                                    $mappedCategory = 'NEW_MOBILE_SALE';
                                    $hasMobile = true;
                                } elseif ($categorySlug === 'mobile-old') {
                                    $mappedCategory = 'OLD_MOBILE_SALE';
                                    $hasMobile = true;
                                } elseif ($categorySlug === 'accessory') {
                                    $mappedCategory = 'ACCESSORY_SALE';
                                } elseif ($categorySlug === 'sim') {
                                    $mappedCategory = 'SIM_SALE';
                                } elseif ($categorySlug === 'recharge') {
                                    $mappedCategory = 'RECHARGE_SALE';
                                } elseif ($categorySlug === 'repair-service') {
                                    $mappedCategory = 'REPAIR';
                                }
                                
                                $subBalances[$mappedCategory] += $itemShare;
                            }
                        } else {
                            $subBalances['NEW_MOBILE_SALE'] += $movement;
                            $hasMobile = true;
                        }
                    } else {
                        $subBalances['NEW_MOBILE_SALE'] += $movement;
                        $hasMobile = true;
                    }
                } elseif ($vType === 'PURCHASE') {
                    $purchaseBalance += $movement;
                    $invoice = $purchaseInvoices[$vId] ?? null;
                    if ($invoice) {
                        $totalItemsVal = $invoice->items->sum('total');
                        if ($totalItemsVal > 0) {
                            foreach ($invoice->items as $item) {
                                $categorySlug = strtolower(optional(optional($item->product)->category)->slug ?? '');
                                $itemRatio = $item->total / $totalItemsVal;
                                $itemShare = $movement * $itemRatio;
                                
                                $mappedCategory = 'NEW_MOBILE_PURCHASE';
                                if ($categorySlug === 'mobile-new') {
                                    $mappedCategory = 'NEW_MOBILE_PURCHASE';
                                    $hasMobile = true;
                                } elseif ($categorySlug === 'mobile-old') {
                                    $mappedCategory = 'OLD_MOBILE_PURCHASE';
                                    $hasMobile = true;
                                } elseif ($categorySlug === 'accessory') {
                                    $mappedCategory = 'ACCESSORY_PURCHASE';
                                } elseif ($categorySlug === 'sim') {
                                    $mappedCategory = 'SIM_PURCHASE';
                                } elseif ($categorySlug === 'recharge') {
                                    $mappedCategory = 'RECHARGE_PURCHASE';
                                }
                                
                                $subBalances[$mappedCategory] += $itemShare;
                            }
                        } else {
                            $subBalances['NEW_MOBILE_PURCHASE'] += $movement;
                            $hasMobile = true;
                        }
                    } else {
                        $subBalances['NEW_MOBILE_PURCHASE'] += $movement;
                        $hasMobile = true;
                    }
                } elseif ($vType === 'RECHARGE_SALE') {
                    $salesBalance += $movement;
                    $subBalances['RECHARGE_SALE'] += $movement;
                } elseif ($vType === 'RECHARGE_PURCHASE') {
                    $purchaseBalance += $movement;
                    $subBalances['RECHARGE_PURCHASE'] += $movement;
                } elseif ($vType === 'REPAIR') {
                    $repairsBalance += $movement;
                    $subBalances['REPAIR'] += $movement;
                } elseif ($vType === 'RECEIPT' || $vType === 'PAYMENT') {
                    $txType = $transactionMap[$vId] ?? null;
                    $txRefId = $transactionEntityIdMap[$vId] ?? null;
                    $txCategory = $transactionCategoryMap[$vId] ?? null;
                    
                    if ($txType === 'App\Models\SaleInvoice' || $txType === 'sale') {
                        $salesBalance += $movement;
                    } elseif ($txType === 'App\Models\PurchaseInvoice' || $txType === 'purchase') {
                        $purchaseBalance += $movement;
                    } elseif ($txType === 'App\Models\RepairRequest' || $txType === 'repair') {
                        $repairsBalance += $movement;
                    } else {
                        $worksBalance += $movement;
                    }
 
                    if ($txCategory === 'RECHARGE_SALE') {
                        $subBalances['RECHARGE_SALE'] += $movement;
                    } elseif ($txCategory === 'RECHARGE_PURCHASE') {
                        $subBalances['RECHARGE_PURCHASE'] += $movement;
                    } elseif (($txType === 'App\Models\SaleInvoice' || $txType === 'sale') && $txRefId) {
                        $invoice = $saleInvoices[$txRefId] ?? null;
                        if ($invoice) {
                            $totalItemsVal = $invoice->items->sum('total');
                            if ($totalItemsVal > 0) {
                                foreach ($invoice->items as $item) {
                                    $categorySlug = strtolower(optional(optional($item->product)->category)->slug ?? '');
                                    $itemRatio = $item->total / $totalItemsVal;
                                    $itemShare = $movement * $itemRatio;
                                    
                                    $mappedCategory = 'NEW_MOBILE_SALE';
                                    if ($categorySlug === 'mobile-new') {
                                        $mappedCategory = 'NEW_MOBILE_SALE';
                                        $hasMobile = true;
                                    } elseif ($categorySlug === 'mobile-old') {
                                        $mappedCategory = 'OLD_MOBILE_SALE';
                                        $hasMobile = true;
                                    } elseif ($categorySlug === 'accessory') {
                                        $mappedCategory = 'ACCESSORY_SALE';
                                    } elseif ($categorySlug === 'sim') {
                                        $mappedCategory = 'SIM_SALE';
                                    } elseif ($categorySlug === 'recharge') {
                                        $mappedCategory = 'RECHARGE_SALE';
                                    } elseif ($categorySlug === 'repair-service') {
                                        $mappedCategory = 'REPAIR';
                                    }
                                    
                                    $subBalances[$mappedCategory] += $itemShare;
                                }
                            } else {
                                $subBalances['NEW_MOBILE_SALE'] += $movement;
                                $hasMobile = true;
                            }
                        } else {
                            $subBalances['NEW_MOBILE_SALE'] += $movement;
                            $hasMobile = true;
                        }
                    } elseif (($txType === 'App\Models\PurchaseInvoice' || $txType === 'purchase') && $txRefId) {
                        $invoice = $purchaseInvoices[$txRefId] ?? null;
                        if ($invoice) {
                            $totalItemsVal = $invoice->items->sum('total');
                            if ($totalItemsVal > 0) {
                                foreach ($invoice->items as $item) {
                                    $categorySlug = strtolower(optional(optional($item->product)->category)->slug ?? '');
                                    $itemRatio = $item->total / $totalItemsVal;
                                    $itemShare = $movement * $itemRatio;
                                    
                                    $mappedCategory = 'NEW_MOBILE_PURCHASE';
                                    if ($categorySlug === 'mobile-new') {
                                        $mappedCategory = 'NEW_MOBILE_PURCHASE';
                                        $hasMobile = true;
                                    } elseif ($categorySlug === 'mobile-old') {
                                        $mappedCategory = 'OLD_MOBILE_PURCHASE';
                                        $hasMobile = true;
                                    } elseif ($categorySlug === 'accessory') {
                                        $mappedCategory = 'ACCESSORY_PURCHASE';
                                    } elseif ($categorySlug === 'sim') {
                                        $mappedCategory = 'SIM_PURCHASE';
                                    } elseif ($categorySlug === 'recharge') {
                                        $mappedCategory = 'RECHARGE_PURCHASE';
                                    }
                                    
                                    $subBalances[$mappedCategory] += $itemShare;
                                }
                            } else {
                                $subBalances['NEW_MOBILE_PURCHASE'] += $movement;
                                $hasMobile = true;
                            }
                        } else {
                            $subBalances['NEW_MOBILE_PURCHASE'] += $movement;
                            $hasMobile = true;
                        }
                    } elseif (($txType === 'App\Models\RepairRequest' || $txType === 'repair') && $txRefId) {
                        $subBalances['REPAIR'] += $movement;
                    } else {
                        $subBalances['OTHER'] += $movement;
                    }
                } else {
                    $worksBalance += $movement;
                    $subBalances['OTHER'] += $movement;
                }
            }
            
            return [
                'id' => $entity->id,
                'name' => $entity->name,
                'phone' => $entity->phone,
                'address' => $entity->address,
                'type' => $entity->type,
                'opening_balance' => $entity->opening_balance,
                'balance_type' => $entity->balance_type,
                'net_balance' => $closing,
                'sales_balance' => $salesBalance,
                'purchase_balance' => $purchaseBalance,
                'repairs_balance' => $repairsBalance,
                'works_balance' => $worksBalance,
                'sub_balances' => $subBalances,
                'has_mobile' => $hasMobile,
                'is_asset_account' => false,
            ];
        })->filter(function($e) use ($query) {
            // Show all entities including zero balance entities
            return true;
        })->values();

        return response()->json($results);
    }

    /**
     * Get overall summary of all entities (Receivable vs Payable)
     */
    public function summary()
    {
        $entities = DB::select("
            SELECT 
                e.id, 
                e.opening_balance * CASE WHEN e.balance_type = 'RECEIVABLE' THEN 1 ELSE -1 END as op_bal,
                COALESCE(SUM(l.debit), 0) as total_debit,
                COALESCE(SUM(l.credit), 0) as total_credit
            FROM entities e
            LEFT JOIN ledgers l ON e.id = l.entity_id
            WHERE e.type != 'RETAILER'
            GROUP BY e.id, e.opening_balance, e.balance_type
        ");

        $receivable = 0;
        $payable = 0;
        
        foreach($entities as $e) {
            $bal = $e->op_bal + $e->total_debit - $e->total_credit;
            if ($bal > 0) $receivable += $bal;
            if ($bal < 0) $payable += abs($bal);
        }

        return response()->json([
            'overallTotal' => $receivable - $payable,
            'receivable' => $receivable,
            'payable' => $payable,
        ]);
    }

    /**
     * Get detailed breakdown of accounts contributing to summary totals
     */
    public function breakdown(Request $request)
    {
        $type = $request->query('type', 'OVERALL'); // RECEIVABLE, PAYABLE, OVERALL
        
        $entities = Entity::where('type', '!=', 'RETAILER')->get();
        $accounting = app(AccountingService::class);
        
        $results = [];
        foreach($entities as $entity) {
            $balance = $accounting->getClosingBalance($entity);
            
            if (round($balance, 2) == 0) continue;
            
            if ($type === 'RECEIVABLE' && $balance <= 0) continue;
            if ($type === 'PAYABLE' && $balance >= 0) continue;
            
            $results[] = [
                'id' => $entity->id,
                'name' => $entity->name,
                'phone' => $entity->phone,
                'address' => $entity->address,
                'type' => $entity->type,
                'balance' => (float)$balance
            ];
        }
        
        // Sort by magnitude of balance
        usort($results, function($a, $b) {
            return abs($b['balance']) <=> abs($a['balance']);
        });
        
        return response()->json($results);
    }
}
