<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\OldMobilePurchase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OldMobileController extends Controller
{
    use \App\Traits\SyncsWithCustomer;
    protected $transactionService;

    public function __construct(\App\Services\TransactionService $transactionService)
    {
        $this->transactionService = $transactionService;
    }

    /**
     * Post the ledger transaction(s) for an old-mobile purchase. Always posts
     * one "payable" leg for the FULL purchase price first (Credit — this is
     * what the shop now owes the seller), so the ledger shows the real total
     * up front regardless of how it ends up funded. Then settles whatever
     * portion was paid now (Debit, "cash paid" leg, dual-posts to Cash/Bank),
     * and/or whatever portion is Reserve-mode exchange credit (Debit,
     * "exchange credit" leg, which also tops up the customer's wallet) —
     * together those net the payable back to zero for anything actually
     * paid or parked in the wallet. Adjust-mode credit gets neither leg: the
     * payable simply stands, so it nets straight against whatever the
     * customer already owes — that IS "reduces what they owe right now" on
     * a running-balance ledger, and posting a second leg to cancel it back
     * out would silently erase the trade-in's value (see 2026-10-01 fix —
     * that's exactly what the bug did before this comment changed).
     * A pay-later purchase likewise leaves its cash portion standing as
     * PAYABLE until settled via the normal Entity Ledger Settle.
     */
    private function recordPurchaseTransactions(OldMobilePurchase $purchase, array $data): void
    {
        if ($purchase->purchase_price <= 0) return;

        // exchange_credit_amount is how much of purchase_price is credited —
        // null means "the full amount" (a plain full-exchange purchase).
        // Whatever's left (always 0 when is_exchange is off) is cash.
        $creditAmount = $purchase->is_exchange
            ? min((float) ($purchase->exchange_credit_amount ?? $purchase->purchase_price), (float) $purchase->purchase_price)
            : 0;
        $cashAmount = (float) $purchase->purchase_price - $creditAmount;

        $this->transactionService->recordForModel($purchase, [
            'type'             => 'IN',
            'category'         => 'OLD_MOBILE_PURCHASE',
            'amount'           => (float) $purchase->purchase_price,
            'payment_mode'     => 'PAYABLE',
            'description'      => "Old mobile purchase (payable): {$purchase->model_name} from " . ($purchase->customer->name ?? 'Customer'),
            'transaction_date' => $purchase->purchase_date,
            'shop_id'          => $purchase->shop_id,
        ]);

        // Only Reserve mode pulls the credit off the ledger and parks it in
        // the customer's wallet — that's the only case that needs a leg to
        // cancel the payable back out. Adjust mode leaves the payable above
        // standing untouched, so it nets naturally against the customer's
        // existing balance instead of vanishing into a wash.
        if ($creditAmount > 0 && $purchase->exchange_credit_mode === 'reserve') {
            if ($purchase->customer_id) {
                \App\Models\Customer::where('id', $purchase->customer_id)
                    ->increment('exchange_credit_balance', $creditAmount);
            }
            $this->transactionService->recordForModel($purchase, [
                'type'             => 'OUT',
                'category'         => 'OLD_MOBILE_EXCHANGE',
                'amount'           => $creditAmount,
                'payment_mode'     => 'EXCHANGE',
                'description'      => "Kept in customer's wallet for next purchase: {$purchase->model_name} from " . ($purchase->customer->name ?? 'Customer'),
                'transaction_date' => $purchase->purchase_date,
                'shop_id'          => $purchase->shop_id,
            ]);
        }

        // Pay Later can still carry a part paid on the spot (paid_now_amount):
        // only that much leaves the till now, the rest stays payable.
        $payNow = self::payNowAmount($purchase->pay_later, $cashAmount, $purchase->paid_now_amount);
        if ($payNow <= 0) return;

        $sellerName = $purchase->customer->name ?? 'Customer';
        $this->transactionService->recordForModel($purchase, [
            'type'             => 'OUT',
            'category'         => 'OLD_MOBILE_PURCHASE_PAYMENT',
            'amount'           => $payNow,
            'payment_mode'     => $data['payment_mode'] ?? 'CASH',
            'payment_lines'    => $data['payment_lines'] ?? null,
            'description'      => $purchase->pay_later
                ? "Part paid now for old mobile purchase: {$purchase->model_name} from {$sellerName} (₹" . number_format($cashAmount - $payNow, 2) . " still to pay)"
                : "Cash paid for old mobile purchase: {$purchase->model_name} from {$sellerName}",
            'transaction_date' => $purchase->purchase_date,
            'shop_id'          => $purchase->shop_id,
        ]);
    }

    /** What actually leaves the till at purchase time for this much cash due. */
    private static function payNowAmount($payLater, float $cashAmount, $paidNow): float
    {
        if ($cashAmount <= 0) return 0;
        if (!$payLater) return $cashAmount;
        return round(max(0, min((float) ($paidNow ?? 0), $cashAmount)), 2);
    }

    /**
     * Pay Later's part-paid-now amount must be under what's due — paying it
     * all means it isn't Pay Later. Returns an error message, or null.
     */
    private static function paidNowError(array $data, float $cashAmount): ?string
    {
        $paidNow = (float) ($data['paid_now_amount'] ?? 0);
        if ($paidNow <= 0) return null;
        if (!($data['pay_later'] ?? false)) return null;
        if ($paidNow >= $cashAmount - 0.001) {
            return 'Paid now (₹' . number_format($paidNow, 2) . ') must be less than the total ₹' . number_format($cashAmount, 2) . ' — if the full amount is paid, turn Pay Later off.';
        }
        return null;
    }

    /**
     * Old-mobile purchases caught by the pre-2026-10-01 bug: "Adjust against
     * existing balance" exchange credit silently cancelled itself out
     * instead of reducing what the customer owed (see recordPurchaseTransactions
     * doc comment). Detected by the tell-tale leftover OLD_MOBILE_EXCHANGE
     * transaction leg that only that buggy code path ever created for
     * Adjust-mode purchases — new ones never create it, so this list is
     * naturally bounded to historical records and won't pick up anything
     * fixed going forward. Owner/admin review each one and resolve it here;
     * resolved rows drop off the list.
     */
    public function exchangeCreditIssues(Request $request)
    {
        $user = $request->user();
        if (! $user->hasFullAccess()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $purchases = OldMobilePurchase::with('customer', 'user')
            ->where('is_exchange', true)
            ->where('exchange_credit_mode', 'adjust')
            ->whereNull('exchange_issue_resolved_at')
            ->whereHas('transactions', fn ($q) => $q->where('category', 'OLD_MOBILE_EXCHANGE'))
            ->orderBy('purchase_date')
            ->get();

        // Resolve each purchase's entity + current ledger balance in one batch
        // rather than N+1 — the payable transaction already carries the
        // resolved accounting_entity_id from when it was first posted.
        $entityIds = \App\Models\Transaction::where('entity_type', OldMobilePurchase::class)
            ->whereIn('entity_id', $purchases->pluck('id'))
            ->where('category', 'OLD_MOBILE_PURCHASE')
            ->pluck('accounting_entity_id', 'entity_id');

        $balances = DB::table('entity_balances')
            ->whereIn('entity_id', $entityIds->filter()->unique()->values())
            ->pluck('net_balance', 'entity_id');

        $rows = $purchases->map(function ($p) use ($entityIds, $balances) {
            $creditAmount = (float) ($p->exchange_credit_amount ?? $p->purchase_price);
            $entityId = $entityIds->get($p->id);
            return [
                'id'                   => $p->id,
                'purchase_date'        => $p->purchase_date,
                'model_name'           => $p->model_name,
                'imei'                 => $p->imei,
                'purchase_price'       => (float) $p->purchase_price,
                'credit_amount'        => $creditAmount,
                'customer_id'          => $p->customer_id,
                'customer_name'        => $p->customer->name ?? null,
                'customer_phone'       => $p->customer->phone ?? null,
                'current_balance'      => $entityId ? (float) ($balances->get($entityId) ?? 0) : null,
                'entity_id'            => $entityId,
                'recorded_by'          => $p->user->name ?? null,
            ];
        })->values();

        return response()->json($rows);
    }

    /**
     * Resolve one exchange-credit audit row after manual review.
     */
    public function resolveExchangeCreditIssue(Request $request, OldMobilePurchase $oldMobilePurchase)
    {
        $user = $request->user();
        if (! $user->hasFullAccess()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'action' => 'required|in:credit_ledger,move_to_wallet,ignore',
            'note'   => 'nullable|string|max:500',
        ]);

        if ($oldMobilePurchase->exchange_issue_resolved_at) {
            return response()->json(['message' => 'This has already been resolved.'], 422);
        }

        $creditAmount = (float) ($oldMobilePurchase->exchange_credit_amount ?? $oldMobilePurchase->purchase_price);
        $customerName = $oldMobilePurchase->customer->name ?? 'Customer';

        if ($data['action'] === 'credit_ledger') {
            $this->transactionService->recordForModel($oldMobilePurchase, [
                'type'             => 'IN',
                'category'         => 'OLD_MOBILE_EXCHANGE_CORRECTION',
                'amount'           => $creditAmount,
                'payment_mode'     => 'CORRECTION',
                'description'      => "Correction: exchange credit wasn't applied for {$oldMobilePurchase->model_name} purchase on " . \Illuminate\Support\Carbon::parse($oldMobilePurchase->purchase_date)->format('d M Y') . " from {$customerName} (data-issue fix)",
                'transaction_date' => now()->toDateString(),
                'shop_id'          => $oldMobilePurchase->shop_id,
            ]);
        } elseif ($data['action'] === 'move_to_wallet') {
            if ($oldMobilePurchase->customer_id) {
                \App\Models\Customer::where('id', $oldMobilePurchase->customer_id)
                    ->increment('exchange_credit_balance', $creditAmount);
            }
            $oldMobilePurchase->exchange_credit_mode = 'reserve';
        }

        $oldMobilePurchase->exchange_issue_resolved_at = now();
        $oldMobilePurchase->exchange_issue_resolution = $data['action'];
        $oldMobilePurchase->exchange_issue_note = $data['note'] ?? null;
        $oldMobilePurchase->exchange_issue_resolved_by = $user->id;
        $oldMobilePurchase->save();

        ActivityLog::log('OLD_MOBILE_EXCHANGE_ISSUE_RESOLVED', $oldMobilePurchase,
            "Exchange credit issue resolved ({$data['action']}): ₹{$creditAmount} for {$oldMobilePurchase->model_name} from {$customerName}" . (($data['note'] ?? null) ? " — {$data['note']}" : '')
        );

        return response()->json($oldMobilePurchase->fresh(['customer']));
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $query = OldMobilePurchase::with('customer', 'user');
        if (! $user->hasFullAccess()) $query->where('shop_id', $user->shop_id);

        if ($request->search) {
            $s = $request->search;
            $query->where(function ($q) use ($s) {
                $q->where('model_name', 'like', "%{$s}%")
                  ->orWhere('imei', 'like', "%{$s}%")
                  ->orWhereHas('customer', function ($cq) use ($s) {
                      $cq->where('name', 'like', "%{$s}%")
                         ->orWhere('phone', 'like', "%{$s}%");
                  });
            });
        }
        if ($request->model_name) $query->where('model_name', 'like', "%{$request->model_name}%");
        if ($request->imei)       $query->where('imei', 'like', "%{$request->imei}%");
        if ($request->from)       $query->where('purchase_date', '>=', $request->from);
        if ($request->to)         $query->where('purchase_date', '<=', $request->to);
        if ($request->type === 'exchange')  $query->where('is_exchange', true);
        if ($request->type === 'pay_later') $query->where('is_exchange', false)->where('pay_later', true);
        if ($request->type === 'cash')      $query->where('is_exchange', false)->where('pay_later', false);

        return response()->json($query->latest()->get());
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'customer_id'    => 'nullable|exists:customers,id',
            'customer_name'  => 'nullable|string|max:150',
            'customer_phone' => 'nullable|string|max:20',
            'model_name'     => 'required|string|max:150',
            'imei'           => 'nullable|string|max:20',
            'purchase_price' => 'required|numeric|min:0',
            'selling_price'  => 'nullable|numeric|min:0',
            'is_exchange'    => 'nullable|boolean',
            'pay_later'      => 'nullable|boolean',
            'ram'            => 'nullable|string|max:50',
            'storage'        => 'nullable|string|max:50',
            'color'          => 'nullable|string|max:100',
            'condition_note' => 'nullable|string',
            'purchase_date'  => 'required|date',
            'payment_mode'   => 'nullable|string',
            'payment_lines'  => 'nullable|array|min:2',
            'payment_lines.*.payment_mode' => 'required_with:payment_lines|string',
            'payment_lines.*.amount'       => 'required_with:payment_lines|numeric|min:0.01',
            'exchange_credit_mode' => 'nullable|in:adjust,reserve',
            // Only meaningful when is_exchange is true — how much of
            // purchase_price is credited; the rest is paid as cash now.
            'exchange_credit_amount' => 'nullable|numeric|min:0.01|lte:purchase_price',
            // Pay Later only: part of the price handed over right now.
            'paid_now_amount' => 'nullable|numeric|min:0',
        ]);

        if (!$data['customer_id'] && !$data['customer_phone']) {
            return response()->json(['message' => 'Customer selection or phone number is required.'], 422);
        }

        if (($data['is_exchange'] ?? false) && ($data['pay_later'] ?? false)) {
            return response()->json(['message' => 'Choose either Exchange Credit or Pay Later, not both.'], 422);
        }

        // The split only makes sense for real cash paid out now — a full trade-in
        // exchange credit and a deferred (pay-later) purchase aren't a cash account
        // movement yet. A partial exchange (is_exchange + a smaller
        // exchange_credit_amount) still has a cash remainder that must be checked.
        $creditAmount = ($data['is_exchange'] ?? false) ? (float) ($data['exchange_credit_amount'] ?? $data['purchase_price']) : 0;
        $cashAmount = (float) $data['purchase_price'] - $creditAmount;
        if ($err = self::paidNowError($data, $cashAmount)) {
            return response()->json(['message' => $err], 422);
        }
        $payNow = self::payNowAmount($data['pay_later'] ?? false, $cashAmount, $data['paid_now_amount'] ?? null);
        if ($payNow > 0 && !\App\Services\TransactionService::paymentLinesSumMatches($data['payment_lines'] ?? null, $payNow)) {
            return response()->json(['message' => 'Split payment lines must add up to the cash amount paid'], 422);
        }

        // Sanitize IMEI: treat placeholder values (000000, empty, all-zeros) as null
        // so MySQL's unique constraint doesn't block multiple phones without real IMEIs.
        $data['imei'] = $this->sanitizeImei($data['imei'] ?? null);

        if ($dup = $this->findDuplicateImeiProduct($data['imei'])) {
            return response()->json(['message' => "IMEI {$data['imei']} is already recorded against \"{$dup->name}\" (Product #{$dup->id}). Please verify the IMEI before saving."], 422);
        }
        $this->releaseImeiIfAlreadySold($data['imei']);

        $data['customer_id'] = $data['customer_id'] ?? $this->syncCustomer($data, 'OLD MOBILE PURCHASE');
        $data['shop_id'] = $user->hasFullAccess() ? $request->shop_id : $user->shop_id;
        $data['user_id'] = $user->id;
        $data['exchange_credit_mode'] = ($data['is_exchange'] ?? false) ? ($data['exchange_credit_mode'] ?? 'adjust') : null;
        $data['exchange_credit_amount'] = ($data['is_exchange'] ?? false) ? ($data['exchange_credit_amount'] ?? null) : null;
        $data['paid_now_amount'] = (($data['pay_later'] ?? false) && (float) ($data['paid_now_amount'] ?? 0) > 0)
            ? round((float) $data['paid_now_amount'], 2) : null;

        return DB::transaction(function () use ($data, $user) {
            $purchase = OldMobilePurchase::create($data);

            // 1. Automatically create a Product for inventory reselling
            $categoryId = \App\Models\Category::mobileOldId();

            $product = \App\Models\Product::create([
                'category_id'       => $categoryId,
                'name'              => $purchase->model_name,
                'sku'               => \App\Models\Product::generateSku($purchase->model_name),
                'imei'              => $purchase->imei, // already sanitized (null if placeholder)
                'purchase_price'    => $purchase->purchase_price,
                'selling_price'     => $purchase->selling_price ?? 0,
                'attributes'        => [
                    'ram'     => $purchase->ram,
                    'storage' => $purchase->storage,
                    'color'   => $purchase->color,
                ]
            ]);

            // Link the product back to the purchase
            $purchase->update(['product_id' => $product->id]);

            // Add 1 stock to the shop's inventory for this product
            \App\Models\Inventory::addStock($purchase->shop_id, $product->id, 1);

            $purchase->load('customer');

            // 2. Record Transaction(s)
            $this->recordPurchaseTransactions($purchase, $data);

            ActivityLog::log('OLD_MOBILE_PURCHASED', $purchase,
                "Old mobile purchased: {$purchase->model_name} from " . ($purchase->customer?->name ?? $purchase->customer_name) . " ₹{$purchase->purchase_price}"
            );

            $this->notifyOwner(
                "📱 *2nd Hand Purchase*\nModel: {$purchase->model_name}" . ($purchase->imei ? "\nIMEI: {$purchase->imei}" : '') .
                "\nFrom: " . ($purchase->customer?->name ?? $purchase->customer_name) .
                "\nAmount: ₹" . number_format($purchase->purchase_price, 2) .
                "\nBy: {$user->name}"
            );

            return response()->json($purchase, 201);
        });
    }

    /**
     * Record several devices bought from the SAME customer in one visit.
     * Each device still becomes its own OldMobilePurchase row with its own
     * Product/Inventory/Transaction entry — identical to store() per item —
     * so every existing report, exchange-credit calc, and resale flow keeps
     * working unchanged. Only the customer-facing form and notification
     * are batched into one.
     */
    public function bulkStore(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'customer_id'    => 'nullable|exists:customers,id',
            'customer_name'  => 'nullable|string|max:150',
            'customer_phone' => 'nullable|string|max:20',
            'customer_address' => 'nullable|string|max:255',
            'purchase_date'  => 'required|date',
            'is_exchange'    => 'nullable|boolean',
            'pay_later'      => 'nullable|boolean',
            'exchange_credit_mode' => 'nullable|in:adjust,reserve',
            'items'          => 'required|array|min:1',
            'items.*.model_name'     => 'required|string|max:150',
            'items.*.imei'           => 'nullable|string|max:20',
            'items.*.purchase_price' => 'required|numeric|min:0',
            'items.*.selling_price'  => 'nullable|numeric|min:0',
            'items.*.ram'            => 'nullable|string|max:50',
            'items.*.storage'        => 'nullable|string|max:50',
            'items.*.color'          => 'nullable|string|max:100',
            'items.*.condition_note' => 'nullable|string',
            // Only meaningful when is_exchange is true — how much of this
            // device's purchase_price is credited; the rest is cash now.
            'items.*.exchange_credit_amount' => 'nullable|numeric|min:0.01|lte:items.*.purchase_price',
            'payment_mode'   => 'nullable|string',
            // Pay Later only: the part of the whole visit's total handed over
            // right now. Spread over the devices in order; the rest stays due.
            'paid_now_amount' => 'nullable|numeric|min:0',
        ]);

        if (!$data['customer_id'] && !$data['customer_phone']) {
            return response()->json(['message' => 'Customer selection or phone number is required.'], 422);
        }

        if (($data['is_exchange'] ?? false) && ($data['pay_later'] ?? false)) {
            return response()->json(['message' => 'Choose either Exchange Credit or Pay Later, not both.'], 422);
        }

        $batchTotal = array_sum(array_map(fn ($i) => (float) $i['purchase_price'], $data['items']));
        if ($err = self::paidNowError($data, $batchTotal)) {
            return response()->json(['message' => $err], 422);
        }
        $paidNowLeft = ($data['pay_later'] ?? false) ? round((float) ($data['paid_now_amount'] ?? 0), 2) : 0;

        // Check every IMEI up front, both against existing products AND against
        // each other within this same batch — otherwise a duplicate only surfaces
        // mid-transaction as a raw 500 (and, worse, only after earlier devices in
        // the same batch already got their inserts attempted).
        $seenInBatch = [];
        foreach ($data['items'] as $i => $item) {
            $imei = $this->sanitizeImei($item['imei'] ?? null);
            if (!$imei) continue;
            if ($dup = $this->findDuplicateImeiProduct($imei)) {
                return response()->json(['message' => "Device #" . ($i + 1) . ": IMEI {$imei} is already recorded against \"{$dup->name}\" (Product #{$dup->id}). Please verify the IMEI before saving."], 422);
            }
            if (isset($seenInBatch[$imei])) {
                return response()->json(['message' => "Device #" . ($i + 1) . ": IMEI {$imei} is duplicated within this same batch (also on Device #{$seenInBatch[$imei]})."], 422);
            }
            $seenInBatch[$imei] = $i + 1;
            $this->releaseImeiIfAlreadySold($imei);
        }

        $customerId = $data['customer_id'] ?? $this->syncCustomer($data, 'OLD MOBILE PURCHASE (BULK)');
        $shopId = $user->hasFullAccess() ? $request->shop_id : $user->shop_id;
        $isExchange = (bool) ($data['is_exchange'] ?? false);
        $payLater = (bool) ($data['pay_later'] ?? false);
        $exchangeCreditMode = $isExchange ? ($data['exchange_credit_mode'] ?? 'adjust') : null;
        $categoryId = \App\Models\Category::mobileOldId();

        // Only tag a batch_id when there's actually more than one device —
        // a single-device bulk submission is indistinguishable from the
        // original single-purchase flow, so leave it ungrouped like those.
        $batchId = count($data['items']) > 1 ? (string) \Illuminate\Support\Str::uuid() : null;

        return DB::transaction(function () use ($data, $user, $customerId, $shopId, $isExchange, $payLater, $exchangeCreditMode, $categoryId, $batchId, $paidNowLeft) {
            $created = [];
            $totalAmount = 0;

            foreach ($data['items'] as $item) {
                $paidNowHere = min($paidNowLeft, (float) $item['purchase_price']);
                $paidNowLeft = round($paidNowLeft - $paidNowHere, 2);
                $purchase = OldMobilePurchase::create([
                    'customer_id'    => $customerId,
                    'shop_id'        => $shopId,
                    'user_id'        => $user->id,
                    'batch_id'       => $batchId,
                    'model_name'     => $item['model_name'],
                    'imei'           => $this->sanitizeImei($item['imei'] ?? null),
                    'purchase_price' => $item['purchase_price'],
                    'selling_price'  => $item['selling_price'] ?? 0,
                    'is_exchange'    => $isExchange,
                    'exchange_credit_mode' => $exchangeCreditMode,
                    'exchange_credit_amount' => $isExchange ? ($item['exchange_credit_amount'] ?? null) : null,
                    'pay_later'      => $payLater,
                    'paid_now_amount' => $paidNowHere > 0 ? $paidNowHere : null,
                    'ram'            => $item['ram'] ?? null,
                    'storage'        => $item['storage'] ?? null,
                    'color'          => $item['color'] ?? null,
                    'condition_note' => $item['condition_note'] ?? null,
                    'purchase_date'  => $data['purchase_date'],
                ]);

                $product = \App\Models\Product::create([
                    'category_id'    => $categoryId,
                    'name'           => $purchase->model_name,
                    'sku'            => \App\Models\Product::generateSku($purchase->model_name),
                    'imei'           => $purchase->imei,
                    'purchase_price' => $purchase->purchase_price,
                    'selling_price'  => $purchase->selling_price ?? 0,
                    'attributes'     => [
                        'ram'     => $purchase->ram,
                        'storage' => $purchase->storage,
                        'color'   => $purchase->color,
                    ]
                ]);

                $purchase->update(['product_id' => $product->id]);
                \App\Models\Inventory::addStock($shopId, $product->id, 1);
                $purchase->load('customer');

                $this->recordPurchaseTransactions($purchase, $data);

                $totalAmount += (float) $purchase->purchase_price;
                $created[] = $purchase;
            }

            $customerName = $created[0]->customer->name ?? ($data['customer_name'] ?? 'Customer');
            $modelList = collect($created)->map(fn ($p) => $p->model_name . ($p->imei ? " (IMEI: {$p->imei})" : ''))->implode("\n• ");

            ActivityLog::log('OLD_MOBILE_PURCHASED_BULK', $created[0],
                count($created) . " old mobiles purchased from {$customerName}: ₹" . number_format($totalAmount, 2)
            );

            $this->notifyOwner(
                "📱 *2nd Hand Purchase (" . count($created) . " devices)*\n• {$modelList}" .
                "\nFrom: {$customerName}" .
                "\nTotal: ₹" . number_format($totalAmount, 2) .
                "\nBy: {$user->name}"
            );

            return response()->json($created, 201);
        });
    }

    public function show(Request $request, OldMobilePurchase $oldMobilePurchase)
    {
        $user = $request->user();
        if (! $user->hasFullAccess() && $oldMobilePurchase->shop_id !== $user->shop_id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $oldMobilePurchase->load('customer', 'user');

        // How the cash portion was actually paid (one line, or one per split
        // mode) — lets the Edit form pre-fill it instead of silently
        // re-recording everything as CASH on save. Bank/UPI mirror entries
        // aren't linked to the purchase, so this is just the real payout legs.
        $oldMobilePurchase->setAttribute('payout_payment_lines',
            \App\Models\Transaction::where('entity_type', OldMobilePurchase::class)
                ->where('entity_id', $oldMobilePurchase->id)
                ->where('category', 'OLD_MOBILE_PURCHASE_PAYMENT')
                ->where(fn ($q) => $q->whereNull('is_internal_transfer')->orWhere('is_internal_transfer', false))
                ->orderBy('id')
                ->get(['payment_mode', 'amount'])
                ->map(fn ($t) => ['payment_mode' => $t->payment_mode, 'amount' => (float) $t->amount])
                ->values()
        );

        return response()->json($oldMobilePurchase);
    }

    public function update(Request $request, OldMobilePurchase $oldMobilePurchase)
    {
        $user = $request->user();
        if (! $user->hasFullAccess() && $oldMobilePurchase->shop_id !== $user->shop_id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'customer_id'    => 'nullable|exists:customers,id',
            'customer_name'  => 'nullable|string|max:150',
            'customer_phone' => 'nullable|string|max:20',
            'model_name'     => 'required|string|max:150',
            'imei'           => 'nullable|string|max:20',
            'purchase_price' => 'required|numeric|min:0',
            'selling_price'  => 'nullable|numeric|min:0',
            'is_exchange'    => 'nullable|boolean',
            'pay_later'      => 'nullable|boolean',
            'exchange_credit_mode' => 'nullable|in:adjust,reserve',
            'ram'            => 'nullable|string|max:50',
            'storage'        => 'nullable|string|max:50',
            'color'          => 'nullable|string|max:100',
            'condition_note' => 'nullable|string',
            'purchase_date'  => 'required|date',
            'payment_mode'   => 'nullable|string',
            'payment_lines'  => 'nullable|array|min:2',
            'payment_lines.*.payment_mode' => 'required_with:payment_lines|string',
            'payment_lines.*.amount'       => 'required_with:payment_lines|numeric|min:0.01',
            'exchange_credit_amount' => 'nullable|numeric|min:0.01|lte:purchase_price',
            // Pay Later only: part of the price handed over right now.
            'paid_now_amount' => 'nullable|numeric|min:0',
        ]);

        if (!$data['customer_id'] && !$data['customer_phone']) {
            return response()->json(['message' => 'Customer selection or phone number is required.'], 422);
        }

        if (($data['is_exchange'] ?? false) && ($data['pay_later'] ?? false)) {
            return response()->json(['message' => 'Choose either Exchange Credit or Pay Later, not both.'], 422);
        }

        $creditAmount = ($data['is_exchange'] ?? false) ? (float) ($data['exchange_credit_amount'] ?? $data['purchase_price']) : 0;
        $cashAmount = (float) $data['purchase_price'] - $creditAmount;
        if ($err = self::paidNowError($data, $cashAmount)) {
            return response()->json(['message' => $err], 422);
        }
        $payNow = self::payNowAmount($data['pay_later'] ?? false, $cashAmount, $data['paid_now_amount'] ?? null);
        if ($payNow > 0 && !\App\Services\TransactionService::paymentLinesSumMatches($data['payment_lines'] ?? null, $payNow)) {
            return response()->json(['message' => 'Split payment lines must add up to the cash amount paid'], 422);
        }

        $sanitizedImei = $this->sanitizeImei($data['imei'] ?? null);
        if ($dup = $this->findDuplicateImeiProduct($sanitizedImei, $oldMobilePurchase->product_id)) {
            return response()->json(['message' => "IMEI {$sanitizedImei} is already recorded against \"{$dup->name}\" (Product #{$dup->id}). Please verify the IMEI before saving."], 422);
        }
        $this->releaseImeiIfAlreadySold($sanitizedImei, $oldMobilePurchase->product_id);

        // Check if the associated product has already been sold
        if ($oldMobilePurchase->product_id) {
            $isSold = \App\Models\SaleItem::where('product_id', $oldMobilePurchase->product_id)
                ->whereHas('invoice', function($q) {
                    $q->where('is_cancelled', false);
                })
                ->exists();
            if ($isSold) {
                return response()->json(['message' => 'Cannot edit this purchase because the device has already been sold.'], 422);
            }
        }

        $data['customer_id'] = $data['customer_id'] ?? $this->syncCustomer($data, 'OLD MOBILE PURCHASE');
        $data['exchange_credit_mode'] = ($data['is_exchange'] ?? false) ? ($data['exchange_credit_mode'] ?? 'adjust') : null;
        $data['exchange_credit_amount'] = ($data['is_exchange'] ?? false) ? ($data['exchange_credit_amount'] ?? null) : null;
        $data['paid_now_amount'] = (($data['pay_later'] ?? false) && (float) ($data['paid_now_amount'] ?? 0) > 0)
            ? round((float) $data['paid_now_amount'], 2) : null;

        // If the previous version of this purchase reserved wallet credit,
        // reverse that first — otherwise editing it (e.g. changing the price,
        // or switching modes) would leave the wallet holding a stale amount
        // instead of reflecting only what this purchase currently represents.
        if ($oldMobilePurchase->is_exchange && $oldMobilePurchase->exchange_credit_mode === 'reserve' && $oldMobilePurchase->customer_id) {
            // Don't let an edit pull back reserved credit the customer has
            // already spent on a sale — that would leave their wallet negative.
            $oldReserved = (float) ($oldMobilePurchase->exchange_credit_amount ?? $oldMobilePurchase->purchase_price);
            $newReserved = (($data['is_exchange'] ?? false) && $data['exchange_credit_mode'] === 'reserve'
                    && (int) $data['customer_id'] === (int) $oldMobilePurchase->customer_id)
                ? (float) ($data['exchange_credit_amount'] ?? $data['purchase_price'])
                : 0;
            $wallet = (float) \App\Models\Customer::where('id', $oldMobilePurchase->customer_id)->value('exchange_credit_balance');
            if ($wallet - $oldReserved + $newReserved < -0.01) {
                $spent = $oldReserved - $wallet;
                return response()->json([
                    'message' => "₹" . number_format($spent, 2) . " of this purchase's reserved credit was already used on a sale, so it can't be reduced or moved below that. Edit or cancel that sale first.",
                ], 422);
            }

            \App\Models\Customer::where('id', $oldMobilePurchase->customer_id)
                ->decrement('exchange_credit_balance', $oldReserved);
        }

        // Update purchase record
        $oldMobilePurchase->update($data);

        // Sanitize IMEI before updating
        $data['imei'] = $this->sanitizeImei($data['imei'] ?? null);

        // Update associated product
        if ($oldMobilePurchase->product_id) {
            $categoryId = \App\Models\Category::mobileOldId();

            $product = \App\Models\Product::find($oldMobilePurchase->product_id);
            if ($product) {
                $product->update([
                    'category_id'    => $categoryId,
                    'name'           => $oldMobilePurchase->model_name,
                    'imei'           => $this->sanitizeImei($oldMobilePurchase->imei),
                    'purchase_price' => $oldMobilePurchase->purchase_price,
                    'selling_price'  => $oldMobilePurchase->selling_price ?? 0,
                    'attributes'     => [
                        'ram'     => $oldMobilePurchase->ram,
                        'storage' => $oldMobilePurchase->storage,
                        'color'   => $oldMobilePurchase->color,
                    ]
                ]);
            }
        }

        // Sync associated Transaction record(s) — the number of legs can change
        // between edits (e.g. switching Pay Later on/off), so it's simplest and
        // safest to always wipe and re-record rather than try to patch rows in place.
        \App\Models\Transaction::where('entity_type', OldMobilePurchase::class)
            ->where('entity_id', $oldMobilePurchase->id)
            ->get()
            ->each(fn ($tx) => $tx->delete());

        $this->recordPurchaseTransactions($oldMobilePurchase, $data);

        ActivityLog::log('OLD_MOBILE_UPDATED', $oldMobilePurchase,
            "Old mobile updated: {$oldMobilePurchase->model_name} — ₹{$oldMobilePurchase->purchase_price}"
        );
        return response()->json($oldMobilePurchase->load('customer', 'user'));
    }

    public function destroy(Request $request, OldMobilePurchase $oldMobilePurchase)
    {
        $user = $request->user();
        if (! $user->hasFullAccess() && $oldMobilePurchase->shop_id !== $user->shop_id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        // Check if the associated product has already been sold
        if ($oldMobilePurchase->product_id) {
            $isSold = \App\Models\SaleItem::where('product_id', $oldMobilePurchase->product_id)
                ->whereHas('invoice', function($q) {
                    $q->where('is_cancelled', false);
                })
                ->exists();
            if ($isSold) {
                return response()->json(['message' => 'Cannot delete this purchase because the device has already been sold.'], 422);
            }
        }

        // A reserved-mode purchase never posted to the ledger — it only lives in
        // the customer's wallet, so reverse that here (never below 0, in case
        // some of it was already spent on a sale in the meantime).
        if ($oldMobilePurchase->is_exchange && $oldMobilePurchase->exchange_credit_mode === 'reserve' && $oldMobilePurchase->customer_id) {
            $reservedAmount = (float) ($oldMobilePurchase->exchange_credit_amount ?? $oldMobilePurchase->purchase_price);
            \App\Models\Customer::where('id', $oldMobilePurchase->customer_id)
                ->update(['exchange_credit_balance' => DB::raw('GREATEST(0, exchange_credit_balance - ' . $reservedAmount . ')')]);
        }

        // Delete associated transaction records (individual deletes fire model events → cleans ledger table)
        $linkedTransactions = \App\Models\Transaction::where('entity_type', OldMobilePurchase::class)
            ->where('entity_id', $oldMobilePurchase->id)
            ->get();

        // Fallback: catch transactions created without entity_type/entity_id (older records or duplicate entries)
        if ($linkedTransactions->isEmpty()) {
            $oldMobilePurchase->loadMissing('customer');
            $category = $oldMobilePurchase->is_exchange ? 'OLD_MOBILE_EXCHANGE' : 'OLD_MOBILE_PURCHASE';
            $customerName = $oldMobilePurchase->customer?->name;
            if ($customerName) {
                $linkedTransactions = \App\Models\Transaction::where('category', $category)
                    ->where('amount', $oldMobilePurchase->purchase_price)
                    ->where('transaction_date', $oldMobilePurchase->purchase_date)
                    ->where('entity_name', $customerName)
                    ->get();
            }
        }

        foreach ($linkedTransactions as $tx) {
            $tx->delete();
        }

        // Revert stock and delete associated product. This must be a hard delete, not
        // Product's default soft delete — products.imei has a UNIQUE index, and MySQL
        // doesn't exempt soft-deleted rows from it, so a soft-deleted product's IMEI
        // would permanently block re-purchasing that same physical phone later (the
        // guard above already confirmed it was never sold, so nothing references it).
        if ($oldMobilePurchase->product_id) {
            \App\Models\Inventory::removeStock($oldMobilePurchase->shop_id, $oldMobilePurchase->product_id, 1);
            \App\Models\Product::withTrashed()->where('id', $oldMobilePurchase->product_id)->forceDelete();
        }

        ActivityLog::log('OLD_MOBILE_DELETED', $oldMobilePurchase,
            "Old mobile deleted: {$oldMobilePurchase->model_name} (₹{$oldMobilePurchase->purchase_price})"
        );
        $oldMobilePurchase->delete();

        $this->notifyOwner(
            "🗑️ *2nd Hand Purchase Deleted*\nModel: {$oldMobilePurchase->model_name}" .
            "\nAmount: ₹" . number_format($oldMobilePurchase->purchase_price, 2) . "\nBy: {$user->name}"
        );

        return response()->json(['message' => 'Old mobile purchase deleted successfully.']);
    }

    /**
     * Sanitize IMEI: convert placeholder/blank values to null.
     * MySQL unique constraint allows multiple NULL values, but blocks duplicate non-null values.
     * Users often enter '000000' or similar when they don't have the actual IMEI.
     */
    private function sanitizeImei(?string $imei): ?string
    {
        if (empty($imei)) return null;

        $cleaned = trim($imei);

        // Treat all-zero strings of any length as null (e.g. 000000, 000000000000000)
        if (preg_match('/^0+$/', $cleaned)) return null;

        // Treat obviously invalid/placeholder values as null
        if (in_array(strtolower($cleaned), ['na', 'n/a', 'none', '-', '--', '000'])) return null;

        return $cleaned;
    }

    /**
     * The `products` table has a unique constraint on `imei` — without this
     * check, a genuine duplicate (same phone entered twice, or a retried
     * submission) crashes as a raw 500 Integrity constraint violation
     * instead of a clear, actionable error message.
     *
     * A 2nd-hand shop can legitimately buy the SAME physical device more
     * than once over time (buy it, sell it, buy it back later) — so a
     * product already carrying this IMEI is only a real duplicate if it
     * hasn't been sold yet. If it was already sold, this is a genuine
     * repurchase and must be allowed through (returns null = "not a
     * blocking duplicate").
     */
    private function findDuplicateImeiProduct(?string $imei, ?int $excludeProductId = null): ?\App\Models\Product
    {
        if (!$imei) return null;
        $existing = \App\Models\Product::where('imei', $imei)
            ->when($excludeProductId, fn ($q) => $q->where('id', '!=', $excludeProductId))
            ->first();
        if (!$existing) return null;

        $alreadySold = \App\Models\SaleItem::where('product_id', $existing->id)
            ->whereHas('invoice', fn ($q) => $q->where('is_cancelled', false))
            ->exists();

        return $alreadySold ? null : $existing;
    }

    /**
     * Companion to findDuplicateImeiProduct(): if a product already holds this
     * IMEI but was already sold (so it's not a blocking duplicate), the DB's
     * unique index on products.imei would still reject the new product's
     * INSERT — free it up first. Safe to do: the original sale's own
     * historical record keeps its own independent IMEI snapshot on the
     * SaleItem row, not a live read of products.imei, so this doesn't erase
     * anything from past invoices.
     */
    private function releaseImeiIfAlreadySold(?string $imei, ?int $excludeProductId = null): void
    {
        if (!$imei) return;
        $existing = \App\Models\Product::where('imei', $imei)
            ->when($excludeProductId, fn ($q) => $q->where('id', '!=', $excludeProductId))
            ->first();
        if (!$existing) return;

        $alreadySold = \App\Models\SaleItem::where('product_id', $existing->id)
            ->whereHas('invoice', fn ($q) => $q->where('is_cancelled', false))
            ->exists();
        if ($alreadySold) {
            $existing->update(['imei' => null]);
        }
    }
}
