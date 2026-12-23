<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Entity;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Services\EntityService;
use App\Services\PurchaseReturnService;
use Illuminate\Http\Request;

class PurchaseReturnController extends Controller
{
    public function __construct(private PurchaseReturnService $service) {}

    private function canSee(Request $request, int $shopId): bool
    {
        $user = $request->user();
        return $user->hasFullAccess() || (int) $user->shop_id === $shopId;
    }

    /** What a purchase bill can still send back, line by line. */
    public function returnable(Request $request, PurchaseInvoice $purchaseInvoice)
    {
        if (!$this->canSee($request, (int) $purchaseInvoice->shop_id)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        return response()->json($this->service->returnable($purchaseInvoice));
    }

    public function store(Request $request, PurchaseInvoice $purchaseInvoice)
    {
        $user = $request->user();
        if (!$this->canSee($request, (int) $purchaseInvoice->shop_id)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $data = $request->validate([
            'return_date'              => 'required|date',
            'notes'                    => 'nullable|string|max:1000',
            'refund_amount'            => 'nullable|numeric|min:0',
            'refund_mode'              => 'nullable|string|max:100',
            'lines'                    => 'required|array|min:1',
            'lines.*.purchase_item_id' => 'required|integer',
            'lines.*.imeis'            => 'nullable|array',
            'lines.*.imeis.*'          => 'string|max:100',
            'lines.*.quantity'         => 'nullable|integer|min:0',
            'lines.*.is_damaged'       => 'nullable|boolean',
            'lines.*.return_rate'      => 'required|numeric|min:0',
        ]);

        try {
            $return = $this->service->create($purchaseInvoice, $data, $user->id);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($entity = Entity::find($return->accounting_entity_id)) {
            app(EntityService::class)->syncBalance($entity);
        }

        $units = $return->items()->sum('quantity');
        ActivityLog::log('PURCHASE_RETURN', $user,
            "Purchase Return #{$return->return_no}: {$units} unit(s) back to " . ($purchaseInvoice->supplier->name ?? 'supplier')
            . " against #{$purchaseInvoice->invoice_no} — ₹" . number_format($return->total_amount, 2));
        $this->notifyOwner(
            "↩️ *Purchase Return*\nReturn: #{$return->return_no}\nBill: #{$purchaseInvoice->invoice_no}\nSupplier: " . ($purchaseInvoice->supplier->name ?? '—')
            . "\nUnits: {$units}\nAmount: ₹" . number_format($return->total_amount, 2)
            . ($return->refund_amount > 0 ? "\nRefund: ₹" . number_format($return->refund_amount, 2) . " ({$return->refund_mode})" : "\nAdjusted in supplier account")
            . "\nBy: {$user->name}"
        );

        return response()->json($this->present($return->fresh()), 201);
    }

    public function cancel(Request $request, PurchaseReturn $purchaseReturn)
    {
        $user = $request->user();
        if (!$this->canSee($request, (int) $purchaseReturn->shop_id)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if ($purchaseReturn->is_cancelled) {
            return response()->json(['message' => 'This return is already cancelled.'], 422);
        }

        $this->service->cancel($purchaseReturn, $user->id);

        ActivityLog::log('PURCHASE_RETURN_CANCELLED', $user, "Purchase Return #{$purchaseReturn->return_no} cancelled — stock put back");
        $this->notifyOwner("🗑️ *Purchase Return Cancelled*\nReturn: #{$purchaseReturn->return_no}\nAmount: ₹" . number_format($purchaseReturn->total_amount, 2) . "\nBy: {$user->name}");

        return response()->json(['message' => 'Return cancelled. The items are back in stock.']);
    }

    public function show(Request $request, PurchaseReturn $purchaseReturn)
    {
        if (!$this->canSee($request, (int) $purchaseReturn->shop_id)) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        return response()->json($this->present($purchaseReturn));
    }

    /** Report: every return in the period, with day / month / year totals. */
    public function index(Request $request)
    {
        $user = $request->user();
        $groupBy = in_array($request->group_by, ['day', 'month', 'year'], true) ? $request->group_by : 'day';

        $query = PurchaseReturn::with(['items.product:id,name,category_id', 'items.product.category:id,name', 'supplier:id,name', 'purchaseInvoice:id,invoice_no', 'user:id,name', 'shop:id,name']);
        if (!$user->hasFullAccess()) $query->where('shop_id', $user->shop_id);
        elseif ($request->shop_id) $query->where('shop_id', $request->shop_id);
        if ($request->from) $query->where('return_date', '>=', $request->from);
        if ($request->to) $query->where('return_date', '<=', $request->to);
        if ($request->supplier_id) $query->where('supplier_id', $request->supplier_id);
        if ($request->purchase_invoice_id) $query->where('purchase_invoice_id', $request->purchase_invoice_id);
        if (!filter_var($request->include_cancelled, FILTER_VALIDATE_BOOLEAN)) $query->where('is_cancelled', false);
        if ($request->category_id) {
            $query->whereHas('items.product', fn($q) => $q->where('category_id', $request->category_id));
        }
        if ($s = trim((string) $request->search)) {
            $query->where(function ($q) use ($s) {
                $q->where('return_no', 'like', "%{$s}%")
                  ->orWhereHas('purchaseInvoice', fn($p) => $p->where('invoice_no', 'like', "%{$s}%"))
                  ->orWhereHas('supplier', fn($p) => $p->where('name', 'like', "%{$s}%"))
                  ->orWhereHas('items', fn($i) => $i->where('imei', 'like', "%{$s}%")
                      ->orWhereHas('product', fn($p) => $p->where('name', 'like', "%{$s}%")));
            });
        }

        $returns = $query->orderByDesc('return_date')->orderByDesc('id')->get();
        $rows = $returns->map(fn($r) => $this->present($r))->values();

        $active = $rows->where('is_cancelled', false);
        $totals = [
            'count'          => $active->count(),
            'units'          => $active->sum('units'),
            'purchase_value' => round($active->sum('purchase_value'), 2),
            'total_amount'   => round($active->sum('total_amount'), 2),
            'rate_loss'      => round($active->sum('rate_loss'), 2),
            'refund_amount'  => round($active->sum('refund_amount'), 2),
            'adjusted'       => round($active->sum('adjusted_amount'), 2),
        ];

        $periods = $active->groupBy(function ($r) use ($groupBy) {
            return match ($groupBy) {
                'year'  => substr($r['return_date'], 0, 4),
                'month' => substr($r['return_date'], 0, 7),
                default => $r['return_date'],
            };
        })->map(fn($g, $period) => [
            'period'         => (string) $period,
            'count'          => $g->count(),
            'units'          => $g->sum('units'),
            'purchase_value' => round($g->sum('purchase_value'), 2),
            'total_amount'   => round($g->sum('total_amount'), 2),
            'rate_loss'      => round($g->sum('rate_loss'), 2),
            'refund_amount'  => round($g->sum('refund_amount'), 2),
        ])->sortKeysDesc()->values();

        return response()->json(['rows' => $rows, 'totals' => $totals, 'periods' => $periods]);
    }

    private function present(PurchaseReturn $r): array
    {
        $r->loadMissing(['items.product:id,name,category_id', 'items.product.category:id,name', 'supplier:id,name', 'purchaseInvoice:id,invoice_no', 'user:id,name', 'shop:id,name']);
        return [
            'id'                  => $r->id,
            'return_no'           => $r->return_no,
            'return_date'         => $r->return_date->toDateString(),
            'shop_name'           => $r->shop?->name,
            'supplier_id'         => $r->supplier_id,
            'supplier_name'       => $r->supplier?->name,
            'accounting_entity_id'=> $r->accounting_entity_id,
            'purchase_invoice_id' => $r->purchase_invoice_id,
            'invoice_no'          => $r->purchaseInvoice?->invoice_no,
            'units'               => (int) $r->items->sum('quantity'),
            'purchase_value'      => (float) $r->purchase_value,
            'total_amount'        => (float) $r->total_amount,
            'rate_loss'           => round((float) $r->purchase_value - (float) $r->total_amount, 2),
            'refund_amount'       => (float) $r->refund_amount,
            'refund_mode'         => $r->refund_mode,
            'adjusted_amount'     => round((float) $r->total_amount - (float) $r->refund_amount, 2),
            'notes'               => $r->notes,
            'is_cancelled'        => (bool) $r->is_cancelled,
            'created_by'          => $r->user?->name,
            'items'               => $r->items->map(fn($i) => [
                'product_name'  => $i->product?->name,
                'category'      => $i->product?->category?->name,
                'imei'          => $i->imei,
                'quantity'      => $i->quantity,
                'is_damaged'    => $i->is_damaged,
                'purchase_rate' => $i->purchase_rate,
                'return_rate'   => $i->return_rate,
                'total'         => $i->total,
            ])->values(),
        ];
    }
}
