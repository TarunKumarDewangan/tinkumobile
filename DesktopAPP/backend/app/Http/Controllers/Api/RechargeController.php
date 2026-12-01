<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RechargePurchase;
use App\Models\RechargeSale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RechargeController extends Controller
{
    use \App\Traits\SyncsWithCustomer;
    protected $transactionService;

    public function __construct(\App\Services\TransactionService $transactionService)
    {
        $this->transactionService = $transactionService;
    }

    // ── Purchases ──────────────────────────────────────────────────────────
    public function purchaseIndex(Request $request)
    {
        $user = $request->user();
        $query = RechargePurchase::with('supplier', 'user');
        if (! $user->hasFullAccess()) $query->where('shop_id', $user->shop_id);
        return response()->json($query->latest()->get());
    }

    public function purchaseStore(Request $request)
    {
        $this->resolveSupplierId($request);
        $user = $request->user();
        $data = $request->validate([
            'supplier_id'   => 'required|exists:suppliers,id',
            'operator'      => 'required|string|max:50',
            'amount'        => 'nullable|numeric|min:0',
            'cost_price'    => 'nullable|numeric|min:0',
            'purchase_date' => 'required|date',
            'payment_mode'  => 'nullable|string',
            'payment_lines' => 'nullable|array|min:2',
            'payment_lines.*.payment_mode' => 'required_with:payment_lines|string',
            'payment_lines.*.amount'       => 'required_with:payment_lines|numeric|min:0.01',
        ]);
        $data['amount'] = $data['amount'] ?? 0;
        $data['cost_price'] = $data['cost_price'] ?? 0;

        if (!\App\Services\TransactionService::paymentLinesSumMatches($data['payment_lines'] ?? null, (float) $data['cost_price'])) {
            return response()->json(['message' => 'Split payment lines must add up to the cost price'], 422);
        }
        $shopId = $user->hasFullAccess() ? $request->shop_id : $user->shop_id;
        if (in_array($shopId, [null, '', 0, 'null', 'undefined'], true)) {
            $shopId = null;
        }
        if (!$shopId && $user->hasFullAccess()) {
            $shopId = \App\Models\Shop::where('is_main', true)->value('id') ?? \App\Models\Shop::value('id');
        }
        $data['shop_id'] = $shopId;
        $data['user_id'] = $user->id;

        $purchase = DB::transaction(function () use ($data) {
            $purchase = RechargePurchase::create($data);

            // Record Transaction
            $this->transactionService->recordForModel($purchase, [
                'type'             => 'OUT',
                'category'         => 'RECHARGE_PURCHASE',
                'amount'           => $purchase->cost_price,
                'payment_mode'     => $data['payment_mode'] ?? 'CASH',
                'payment_lines'    => $data['payment_lines'] ?? null,
                'description'      => "Recharge stock purchased: {$purchase->operator} (Amount: {$purchase->amount})",
                'transaction_date' => $purchase->purchase_date,
                'shop_id'          => $purchase->shop_id,
            ]);

            return $purchase;
        });

        return response()->json($purchase, 201);
    }

    // ── Sales ───────────────────────────────────────────────────────────────
    public function saleIndex(Request $request)
    {
        $user = $request->user();
        $query = RechargeSale::with('customer', 'user');
        if (! $user->hasFullAccess()) $query->where('shop_id', $user->shop_id);
        return response()->json($query->latest()->get());
    }

    public function saleStore(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'customer_id'    => 'nullable|exists:customers,id',
            'customer_name'  => 'nullable|string|max:150',
            'customer_phone' => 'nullable|string|max:20',
            'mobile_number'  => 'required|string|max:15',
            'operator'       => 'required|string|max:50',
            'amount'         => 'required|numeric|min:0',
            'selling_price'  => 'required|numeric|min:0',
            'sale_date'      => 'required|date',
            'payment_mode'   => 'nullable|string',
            'payment_lines'  => 'nullable|array|min:2',
            'payment_lines.*.payment_mode' => 'required_with:payment_lines|string',
            'payment_lines.*.amount'       => 'required_with:payment_lines|numeric|min:0.01',
        ]);

        $customerId = $data['customer_id'] ?? null;
        $customerPhone = $data['customer_phone'] ?? null;

        if (!$customerId && !$customerPhone) {
            return response()->json(['message' => 'Customer selection or phone number is required.'], 422);
        }

        if (!\App\Services\TransactionService::paymentLinesSumMatches($data['payment_lines'] ?? null, (float) $data['selling_price'])) {
            return response()->json(['message' => 'Split payment lines must add up to the selling price'], 422);
        }

        $data['customer_id'] = $customerId ?? $this->syncCustomer($data, 'RECHARGE');
        $shopId = $user->hasFullAccess() ? $request->shop_id : $user->shop_id;
        if (in_array($shopId, [null, '', 0, 'null', 'undefined'], true)) {
            $shopId = null;
        }
        if (!$shopId && $user->hasFullAccess()) {
            $shopId = \App\Models\Shop::where('is_main', true)->value('id') ?? \App\Models\Shop::value('id');
        }
        $data['shop_id'] = $shopId;
        $data['user_id'] = $user->id;

        $recharge = DB::transaction(function () use ($data) {
            $recharge = RechargeSale::create($data);

            // Record Income Transaction
            if ($recharge->selling_price > 0) {
                $this->transactionService->recordForModel($recharge, [
                    'type'             => 'IN',
                    'category'         => 'RECHARGE_SALE',
                    'amount'           => $recharge->selling_price,
                    'payment_mode'     => $data['payment_mode'] ?? 'CASH',
                    'payment_lines'    => $data['payment_lines'] ?? null,
                    'description'      => "Recharge sale: {$recharge->operator} for {$recharge->mobile_number}",
                    'transaction_date' => $recharge->sale_date,
                    'shop_id'          => $recharge->shop_id,
                ]);
            }

            return $recharge;
        });

        return response()->json($recharge, 201);
    }

    // ── Delete ──────────────────────────────────────────────────────────────

    public function purchaseDestroy(Request $request, $id)
    {
        $purchase = RechargePurchase::findOrFail($id);
        return $this->wipe($request, $purchase, ['RECHARGE_PURCHASE', 'PURCHASE'], 'Recharge stock purchased:');
    }

    public function saleDestroy(Request $request, $id)
    {
        $sale = RechargeSale::findOrFail($id);
        return $this->wipe($request, $sale, ['RECHARGE_SALE', 'SALE'], 'Recharge sale:');
    }

    /**
     * Remove a recharge purchase/sale completely: the record, its payment
     * transaction(s) and their auto-posted bank copies, and every ledger row
     * they made. The operator wallet is worked out from the remaining
     * purchases/sales, so it goes back by itself.
     *
     * Done with plain queries, not $model->delete(), and matched by the
     * "Recharge …" narration too: rows posted before recharges got their own
     * voucher type still say PURCHASE/SALE, sharing ids with real bills.
     */
    private function wipe(Request $request, $model, array $voucherTypes, string $narrationPrefix)
    {
        $user = $request->user();
        if (!$user->hasFullAccess() && !$user->isOwner()) {
            return response()->json(['message' => 'Only the owner can delete recharge entries'], 403);
        }

        DB::transaction(function () use ($model, $voucherTypes, $narrationPrefix) {
            $txIds = \App\Models\Transaction::withTrashed()
                ->where('entity_type', get_class($model))->where('entity_id', $model->id)
                ->pluck('id');
            $mirrorIds = $txIds->isEmpty() ? collect()
                : \App\Models\Transaction::withTrashed()->whereIn('mirror_of_transaction_id', $txIds)->pluck('id');
            $allTx = $txIds->merge($mirrorIds);

            \App\Models\Ledger::withTrashed()->where(function ($q) use ($allTx, $model, $voucherTypes, $narrationPrefix) {
                $q->where(fn($w) => $w->whereIn('voucher_type', $voucherTypes)->where('voucher_id', $model->id)
                    ->where('particulars', 'like', $narrationPrefix . '%'));
                if ($allTx->isNotEmpty()) {
                    $q->orWhere(fn($w) => $w->whereIn('voucher_type', ['RECEIPT', 'PAYMENT'])->whereIn('voucher_id', $allTx));
                }
            })->forceDelete();

            \App\Models\Transaction::withTrashed()->whereIn('id', $allTx)->forceDelete();
            $model->newQuery()->whereKey($model->id)->delete();
        });

        return response()->json(['message' => 'Recharge entry deleted']);
    }

    protected function resolveSupplierId(Request $request)
    {
        $supplierId = $request->input('supplier_id');
        if (is_string($supplierId) && str_starts_with($supplierId, 'entity-')) {
            $entityId = (int) substr($supplierId, 7);
            $entity = \App\Models\Entity::find($entityId);
            if ($entity) {
                if ($entity->relation_type === \App\Models\Supplier::class && $entity->relation_id) {
                    $request->merge(['supplier_id' => $entity->relation_id]);
                } else {
                    // Check if a supplier with the same name already exists to prevent duplicates
                    $supplier = \App\Models\Supplier::where('name', $entity->name)->first();
                    if (!$supplier) {
                        $supplier = \App\Models\Supplier::create([
                            'name'    => $entity->name,
                            'phone'   => $entity->phone ?? '',
                            'address' => $entity->description ?? '',
                            'gst_no'  => $entity->gst_number,
                        ]);
                        
                        $entity->relation_type = \App\Models\Supplier::class;
                        $entity->relation_id   = $supplier->id;
                        $entity->save();
                    } else {
                        $entity->relation_type = \App\Models\Supplier::class;
                        $entity->relation_id   = $supplier->id;
                        $entity->save();
                    }
                    $request->merge(['supplier_id' => $supplier->id]);
                }
            }
        }
    }
}
