<?php

namespace App\Services;

use App\Models\Entity;
use App\Models\Inventory;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\SaleItem;
use App\Models\StockAdjustment;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

/**
 * Sending purchased goods back to their supplier.
 *
 * A returned unit leaves its purchase line the same way a stock transfer
 * takes it out: its IMEI comes off purchase_items.imei and received_quantity
 * goes down, so every stock list, the sale IMEI check and the transfer screen
 * stop offering it with no change of their own. quantity and the bill's
 * totals stay as bought — the return is its own document. A stock_adjustments
 * "remove" row (reason purchase_return) keeps the date-wise stock reports
 * right, and the supplier's ledger gets one PURCHASE_RETURN debit.
 */
class PurchaseReturnService
{
    public const REASON = 'purchase_return';

    public function __construct(private TransactionService $transactions) {}

    private static function imeiList(?string $imeis): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $imeis)), fn($v) => $v !== ''));
    }

    private static function shopOf(PurchaseItem $item, PurchaseInvoice $invoice): int
    {
        return (int) ($item->current_shop_id ?: $invoice->shop_id);
    }

    /**
     * IMEIs of this line that a sale recorded after the purchase already took.
     * A sale from before the purchase is the phone's earlier life (a buyback),
     * not this unit.
     */
    private function soldImeis(PurchaseItem $item, PurchaseInvoice $invoice, array $imeis): array
    {
        if (empty($imeis)) return [];
        $sold = [];
        SaleItem::where('product_id', $item->product_id)
            ->whereNotNull('imei')
            ->where(function ($q) use ($imeis) {
                foreach ($imeis as $imei) $q->orWhere('imei', 'like', "%{$imei}%");
            })
            ->whereHas('invoice', fn($q) => $q->where('is_cancelled', false)->where('created_at', '>=', $invoice->created_at))
            ->get(['imei'])
            ->each(function ($si) use (&$sold) {
                foreach (self::imeiList($si->imei) as $imei) $sold[$imei] = true;
            });
        return array_values(array_filter($imeis, fn($imei) => isset($sold[$imei])));
    }

    /** What each line of a received bill can still be sent back. */
    public function returnable(PurchaseInvoice $invoice): array
    {
        $invoice->loadMissing(['items.product:id,name', 'supplier:id,name']);

        $returned = PurchaseReturnItem::whereIn('purchase_item_id', $invoice->items->pluck('id'))
            ->whereHas('purchaseReturn', fn($q) => $q->where('is_cancelled', false))
            ->selectRaw('purchase_item_id, SUM(quantity) as qty')
            ->groupBy('purchase_item_id')->pluck('qty', 'purchase_item_id');

        // The bill's round-off and discount belong to its goods too: spread
        // them over the lines, so sending everything back comes to exactly
        // the bill total (₹15,547.45 of goods on a ₹15,547 bill → ₹15,547).
        foreach ($invoice->items as $item) $item->setRelation('invoice', $invoice);
        $goods = $invoice->items->sum(fn($i) => (int) $i->quantity * $i->costInclGst());
        $share = ($goods > 0 && (float) $invoice->grand_total > 0) ? (float) $invoice->grand_total / $goods : 1.0;

        $lines = [];
        foreach ($invoice->items as $item) {
            $shopId = self::shopOf($item, $invoice);
            $imeis = self::imeiList($item->imei);
            $damaged = max(0, (int) $item->damaged_quantity);

            if (!empty($imeis)) {
                $sold = $this->soldImeis($item, $invoice, $imeis);
                $available = array_values(array_diff($imeis, $sold));
                $goodQty = count($available);
            } else {
                $sold = [];
                $available = [];
                $onHand = (int) (Inventory::where('shop_id', $shopId)->where('product_id', $item->product_id)->value('stock') ?? 0);
                $goodQty = max(0, min((int) $item->received_quantity - $damaged, $onHand));
            }

            $lines[] = [
                'purchase_item_id' => $item->id,
                'product_id'       => $item->product_id,
                'product_name'     => $item->product->name ?? 'Item',
                'ram'              => $item->ram,
                'storage'          => $item->storage,
                'color'            => $item->color,
                // An IMEI line stays one even after every unit left it.
                'has_imei'         => !empty($imeis) || PurchaseReturnItem::where('purchase_item_id', $item->id)->whereNotNull('imei')->exists(),
                'quantity'         => (int) $item->quantity,
                'received_quantity'=> (int) $item->received_quantity,
                'returned_quantity'=> (int) ($returned[$item->id] ?? 0),
                'purchase_rate'    => round($item->costInclGst() * $share, 2),
                'imeis'            => $available,
                'sold_imeis'       => $sold,
                'good_available'   => $goodQty,
                'damaged_available'=> $damaged,
            ];
        }

        return [
            'invoice' => [
                'id'            => $invoice->id,
                'invoice_no'    => $invoice->invoice_no,
                'purchase_date' => optional($invoice->purchase_date)->toDateString() ?? (string) $invoice->purchase_date,
                'status'        => $invoice->status,
                'supplier'      => $invoice->supplier?->name,
                'grand_total'   => (float) $invoice->grand_total,
            ],
            'lines' => $lines,
        ];
    }

    /**
     * $data: return_date, notes, refund_amount, refund_mode,
     *        lines[]: purchase_item_id, imeis[] (IMEI lines) or quantity, is_damaged, return_rate
     */
    public function create(PurchaseInvoice $invoice, array $data, int $userId): PurchaseReturn
    {
        if ($invoice->status !== 'received') {
            throw new \DomainException('This purchase is still ORDERED — nothing was added to stock, so there is nothing to return. Receive it first.');
        }
        $entityId = PurchaseReturn::supplierEntityId($invoice);
        if (!$entityId) {
            throw new \DomainException("The supplier of #{$invoice->invoice_no} has no ledger account, so the return can't be posted.");
        }

        return DB::transaction(function () use ($invoice, $data, $userId, $entityId) {
            $returnable = collect($this->returnable($invoice)['lines'])->keyBy('purchase_item_id');
            $items = PurchaseItem::where('purchase_invoice_id', $invoice->id)->lockForUpdate()->get()->keyBy('id');

            $rows = [];
            foreach ($data['lines'] as $line) {
                $item = $items[$line['purchase_item_id']] ?? null;
                $info = $returnable[$line['purchase_item_id']] ?? null;
                if (!$item || !$info) throw new \DomainException('An item does not belong to this purchase.');

                $damaged = (bool) ($line['is_damaged'] ?? false);
                $rate = round((float) $line['return_rate'], 2);
                $imeis = array_values(array_unique(array_filter(array_map('trim', $line['imeis'] ?? []))));
                $name = $info['product_name'];

                if (!empty($imeis)) {
                    foreach ($imeis as $imei) {
                        if (!in_array($imei, $info['imeis'], true)) {
                            $why = in_array($imei, $info['sold_imeis'], true) ? 'it is already sold' : 'it is not in stock on this purchase';
                            throw new \DomainException("IMEI {$imei} ({$name}) can't be returned — {$why}.");
                        }
                    }
                    if ($damaged && count($imeis) > $info['damaged_available']) {
                        throw new \DomainException("{$name}: only {$info['damaged_available']} unit(s) were marked damaged.");
                    }
                    foreach ($imeis as $imei) $rows[] = [$item, $info, $imei, 1, $damaged, $rate];
                } else {
                    $qty = (int) ($line['quantity'] ?? 0);
                    if ($qty <= 0) continue;
                    if ($info['has_imei']) throw new \DomainException("{$name}: pick the IMEI of each unit to return.");
                    $max = $damaged ? $info['damaged_available'] : $info['good_available'];
                    if ($qty > $max) {
                        throw new \DomainException("{$name}: only {$max} " . ($damaged ? 'damaged ' : '') . "unit(s) can be returned, {$qty} asked.");
                    }
                    $rows[] = [$item, $info, null, $qty, $damaged, $rate];
                }
            }
            if (empty($rows)) throw new \DomainException('Select at least one item to return.');

            $date = $data['return_date'] ?? now()->toDateString();
            $total = round(array_sum(array_map(fn($r) => $r[3] * $r[5], $rows)), 2);
            $value = round(array_sum(array_map(fn($r) => $r[3] * $r[1]['purchase_rate'], $rows)), 2);
            $refund = round((float) ($data['refund_amount'] ?? 0), 2);
            if ($refund > $total + 0.004) {
                throw new \DomainException('Money received back (₹' . number_format($refund, 2) . ') is more than the return amount (₹' . number_format($total, 2) . ').');
            }

            // Ledger is posted below, once the items exist (the narration lists them).
            $return = PurchaseReturn::withoutEvents(fn() => PurchaseReturn::create([
                'return_no'            => PurchaseReturn::nextReturnNo(),
                'shop_id'              => $invoice->shop_id,
                'purchase_invoice_id'  => $invoice->id,
                'supplier_id'          => $invoice->supplier_id,
                'accounting_entity_id' => $entityId,
                'user_id'              => $userId,
                'return_date'          => $date,
                'purchase_value'       => $value,
                'total_amount'         => $total,
                'refund_amount'        => $refund,
                'refund_mode'          => $refund > 0 ? strtoupper(trim($data['refund_mode'] ?? 'CASH')) : null,
                'notes'                => $data['notes'] ?? null,
            ]));

            foreach ($rows as [$item, $info, $imei, $qty, $damaged, $rate]) {
                $shopId = self::shopOf($item, $invoice);

                if ($imei !== null) {
                    $item->imei = implode(',', array_values(array_filter(self::imeiList($item->imei), fn($v) => $v !== $imei)));
                }
                $item->received_quantity = max(0, (int) $item->received_quantity - $qty);
                if ($damaged) $item->damaged_quantity = max(0, (int) $item->damaged_quantity - $qty);
                $item->save();

                // A damaged unit was never added to stock on receipt.
                if (!$damaged) {
                    try {
                        $imei !== null
                            ? Inventory::removeStockVerifiedByImei($shopId, $item->product_id, $qty)
                            : Inventory::removeStock($shopId, $item->product_id, $qty);
                    } catch (\RuntimeException $e) {
                        throw new \DomainException($e->getMessage(), 0, $e); // not enough stock left
                    }
                }

                $adjustment = StockAdjustment::create([
                    'shop_id'         => $shopId,
                    'product_id'      => $item->product_id,
                    'user_id'         => $userId,
                    'type'            => 'remove',
                    'quantity'        => $qty,
                    'reason'          => self::REASON,
                    'purchase_price'  => $info['purchase_rate'],
                    'notes'           => "Returned to supplier — {$return->return_no} against #{$invoice->invoice_no}"
                                         . ($imei ? " · IMEI {$imei}" : '') . ($damaged ? ' · damaged' : ''),
                    'adjustment_date' => $date,
                ]);

                PurchaseReturnItem::create([
                    'purchase_return_id'  => $return->id,
                    'purchase_item_id'    => $item->id,
                    'product_id'          => $item->product_id,
                    'shop_id'             => $shopId,
                    'imei'                => $imei,
                    'quantity'            => $qty,
                    'is_damaged'          => $damaged,
                    'purchase_rate'       => $info['purchase_rate'],
                    'return_rate'         => $rate,
                    'total'               => round($qty * $rate, 2),
                    'stock_adjustment_id' => $adjustment->id,
                ]);
            }

            $return->postToLedger();

            if ($refund > 0) {
                $supplierName = Entity::find($entityId)?->name ?? $invoice->supplier?->name;
                $this->transactions->recordForModel($return, [
                    'type'                 => 'IN',
                    'category'             => 'PURCHASE_RETURN_REFUND',
                    'amount'               => $refund,
                    'payment_mode'         => $return->refund_mode,
                    'transaction_date'     => $date,
                    'accounting_entity_id' => $entityId,
                    'entity_name'          => $supplierName,
                    'description'          => "Refund for Purchase Return #{$return->return_no} against #{$invoice->invoice_no}",
                ]);
            }

            return $return;
        });
    }

    /** Undo a return: units back on their purchase line and in stock, ledger and refund removed. */
    public function cancel(PurchaseReturn $return, int $userId): void
    {
        if ($return->is_cancelled) return;

        DB::transaction(function () use ($return, $userId) {
            foreach ($return->items()->get() as $row) {
                $item = PurchaseItem::lockForUpdate()->find($row->purchase_item_id);
                if ($item) {
                    if ($row->imei) {
                        $list = self::imeiList($item->imei);
                        if (!in_array($row->imei, $list, true)) $list[] = $row->imei;
                        $item->imei = implode(',', $list);
                    }
                    $item->received_quantity = (int) $item->received_quantity + $row->quantity;
                    if ($row->is_damaged) $item->damaged_quantity = (int) $item->damaged_quantity + $row->quantity;
                    $item->save();
                }
                if (!$row->is_damaged) Inventory::addStock($row->shop_id, $row->product_id, $row->quantity);
                if ($row->stock_adjustment_id) StockAdjustment::where('id', $row->stock_adjustment_id)->delete();
            }

            // One by one so each removes its own ledger row; bank copies too.
            $txs = Transaction::where('entity_type', PurchaseReturn::class)->where('entity_id', $return->id)->get();
            $mirrors = Transaction::whereIn('mirror_of_transaction_id', $txs->pluck('id'))->get();
            foreach ($mirrors->concat($txs) as $tx) $tx->delete();

            $return->update(['is_cancelled' => true, 'cancelled_at' => now(), 'cancelled_by' => $userId]);
        });

        if ($entity = Entity::find($return->accounting_entity_id)) {
            app(EntityService::class)->syncBalance($entity);
        }
    }

    /** Lines of active (not cancelled) returns made from this bill. */
    public function activeReturnItems(PurchaseInvoice $invoice)
    {
        return PurchaseReturnItem::whereHas('purchaseReturn', fn($q) => $q
                ->where('purchase_invoice_id', $invoice->id)->where('is_cancelled', false))
            ->with('purchaseReturn:id,return_no')
            ->get();
    }

    /**
     * Editing a bill rebuilds its lines, so the returned units must still be
     * on the bill afterwards: every returned IMEI on a line of the same
     * product, and enough quantity per product. Returns the problem, or null.
     */
    public function editConflict(PurchaseInvoice $invoice, array $data, $rows): ?string
    {
        if ($rows->isEmpty()) return null;
        $nos = $rows->pluck('purchaseReturn.return_no')->unique()->implode(', ');

        if (($data['status'] ?? 'received') !== 'received') {
            return "Goods from this bill were returned to the supplier ({$nos}). It can't go back to Ordered — cancel the return first.";
        }
        if ((int) $data['supplier_id'] !== (int) $invoice->supplier_id) {
            return "Goods from this bill were returned to this supplier ({$nos}). Cancel the return first to change the supplier.";
        }

        $qtyByProduct = [];
        $imeisByProduct = [];
        foreach ($data['items'] as $item) {
            $pid = (int) ($item['product_id'] ?? 0);
            if (!$pid) continue;
            $qtyByProduct[$pid] = ($qtyByProduct[$pid] ?? 0) + (int) $item['quantity'];
            foreach (self::imeiList($item['imei'] ?? null) as $imei) $imeisByProduct[$pid][$imei] = true;
        }

        $names = \App\Models\Product::whereIn('id', $rows->pluck('product_id'))->pluck('name', 'id');
        foreach ($rows->groupBy('product_id') as $pid => $group) {
            $name = $names[$pid] ?? 'item';
            foreach ($group as $row) {
                if ($row->imei && !isset($imeisByProduct[$pid][$row->imei])) {
                    return "IMEI {$row->imei} ({$name}) was returned to the supplier ({$row->purchaseReturn->return_no}) — keep it on the bill, or cancel that return first.";
                }
            }
            $returned = (int) $group->sum('quantity');
            if (($qtyByProduct[$pid] ?? 0) < $returned) {
                return "{$returned} × {$name} were returned to the supplier ({$nos}) — the bill must keep at least {$returned}, or cancel the return first.";
            }
        }
        return null;
    }

    /**
     * After the bill's lines were rebuilt (every line back at full received
     * quantity, returned IMEIs included), take the returned units off again
     * and point each return line at its new purchase line. Stock is not
     * touched: the edit's quantity diff already left the returned units out.
     */
    public function reapplyAfterEdit(PurchaseInvoice $invoice, $rows): void
    {
        if ($rows->isEmpty()) return;
        $items = PurchaseItem::where('purchase_invoice_id', $invoice->id)->orderBy('id')->get();

        // IMEI units first, so quantity units only use what is left
        foreach ($rows->sortBy(fn($r) => $r->imei ? 0 : 1) as $row) {
            $candidates = $items->where('product_id', $row->product_id);
            $target = null;
            if ($row->imei) {
                $target = $candidates->first(fn($it) => in_array($row->imei, self::imeiList($it->imei), true));
                if (!$target) throw new \DomainException("IMEI {$row->imei} is missing from the bill.");
                $target->imei = implode(',', array_values(array_diff(self::imeiList($target->imei), [$row->imei])));
                $target->received_quantity = max(0, (int) $target->received_quantity - 1);
            } else {
                $left = (int) $row->quantity;
                foreach ($candidates as $it) {
                    $take = min($left, (int) $it->received_quantity);
                    if ($take <= 0) continue;
                    $it->received_quantity = (int) $it->received_quantity - $take;
                    $target ??= $it;
                    $left -= $take;
                    if ($left === 0) break;
                }
                if ($left > 0) throw new \DomainException('The bill no longer has enough quantity for the returned goods.');
            }
            $row->purchase_item_id = $target->id;
            $row->save();
        }
        foreach ($items as $it) if ($it->isDirty()) $it->save();
    }
}
