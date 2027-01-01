<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseItem;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ActivityLog;
use App\Traits\RecordsTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use App\Http\Resources\PurchaseInvoiceResource;

class PurchaseInvoiceController extends Controller
{
    protected $transactionService;

    public function __construct(\App\Services\TransactionService $transactionService)
    {
        $this->transactionService = $transactionService;
    }

    public function index(Request $request)
    {
        $user  = $request->user();
        $query = PurchaseInvoice::with('supplier', 'user', 'items.product.brand');

        if (! $user->hasFullAccess()) {
            $query->where('shop_id', $user->shop_id);
        } elseif ($request->shop_id) {
            $query->where('shop_id', $request->shop_id);
        }

        if ($request->from)   $query->where('purchase_date', '>=', $request->from);
        if ($request->to)     $query->where('purchase_date', '<=', $request->to);
        if ($request->status) $query->where('status', $request->status);
        if ($request->supplier_id) $query->where('supplier_id', $request->supplier_id);

        if ($request->category_id) {
            $query->whereHas('items.product', fn($q) => $q->where('category_id', $request->category_id));
        }
        if ($request->category_group) {
            $group = $request->category_group;
            if ($group === 'new_mobile') {
                $query->whereHas('items.product.category', function($q) {
                    $q->whereIn('slug', ['MOBILE-NEW', 'mobile-new']);
                });
            } elseif ($group === 'old_mobile') {
                $query->whereHas('items.product.category', function($q) {
                    $q->whereIn('slug', ['MOBILE-OLD', 'mobile-old']);
                });
            } elseif ($group === 'other') {
                $query->whereHas('items.product.category', function($q) {
                    $q->whereNotIn('slug', ['MOBILE-NEW', 'mobile-new', 'MOBILE-OLD', 'mobile-old']);
                });
            }
        }

        // Attribute Filters
        if ($request->ram) {
            $query->whereHas('items', fn($q) => $q->where('ram', 'like', "%{$request->ram}%"));
        }
        if ($request->storage) {
            $query->whereHas('items', fn($q) => $q->where('storage', 'like', "%{$request->storage}%"));
        }
        if ($request->color) {
            $query->whereHas('items', fn($q) => $q->where('color', 'like', "%{$request->color}%"));
        }
        if ($request->model) {
            $query->whereHas('items', fn($q) => $q->whereHas('product', fn($pq) => $pq->where('name', 'like', "%{$request->model}%")));
        }
        if ($request->imei) {
            $query->whereHas('items', fn($q) => $q->where('imei', 'like', "%{$request->imei}%"));
        }

        if ($request->search) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('invoice_no', 'like', "%{$search}%")
                  ->orWhereHas('supplier', function($sq) use ($search) {
                      $sq->where('name', 'like', "%{$search}%");
                  });
            });
        }

        $page = $query->latest()->paginate($request->per_page ?? 50);
        $this->attachReturnedQuantities($page->getCollection());
        return PurchaseInvoiceResource::collection($page);
    }

    /**
     * What went back to the supplier from these bills. Each line gets
     * returned_quantity and returned_imeis, and its imei is shown with the
     * returned IMEIs added back so the bill reads as bought (10 bought = 10
     * shown; edit forms count IMEIs for the quantity). In memory only. Each
     * bill gets its returns and the net total after them.
     */
    private function attachReturnedQuantities($invoices): void
    {
        if ($invoices->isEmpty()) return;
        $rows = \App\Models\PurchaseReturnItem::with(['purchaseReturn', 'product:id,name'])
            ->whereHas('purchaseReturn', fn($q) => $q->whereIn('purchase_invoice_id', $invoices->pluck('id'))
                ->where('is_cancelled', false))
            ->get()
            ->groupBy(fn($r) => $r->purchaseReturn->purchase_invoice_id);

        foreach ($invoices as $invoice) {
            $mine = $rows[$invoice->id] ?? collect();
            foreach ($invoice->items as $item) {
                $lineRows = $mine->where('purchase_item_id', $item->id);
                $imeis = $lineRows->pluck('imei')->filter()->values()->all();
                $item->setAttribute('returned_quantity', (int) $lineRows->sum('quantity'));
                $item->setAttribute('returned_imeis', $imeis);
                if ($imeis) {
                    $all = array_values(array_filter(array_map('trim', explode(',', (string) $item->imei)), fn($v) => $v !== ''));
                    $item->setAttribute('imei', implode(',', array_values(array_unique(array_merge($all, $imeis)))));
                }
            }

            $returns = $mine->groupBy('purchase_return_id')->map(function ($group) {
                $r = $group->first()->purchaseReturn;
                return [
                    'id'           => $r->id,
                    'return_no'    => $r->return_no,
                    'return_date'  => $r->return_date?->toDateString() ?? (string) $r->return_date,
                    'total_amount' => (float) $r->total_amount,
                    'purchase_value' => (float) $r->purchase_value,
                    'refund_amount'  => (float) $r->refund_amount,
                    'refund_mode'    => $r->refund_mode,
                    'adjusted'       => round((float) $r->total_amount - (float) $r->refund_amount, 2),
                    'items' => $group->map(fn($i) => [
                        'name'          => $i->product?->name,
                        'imei'          => $i->imei,
                        'quantity'      => (int) $i->quantity,
                        'is_damaged'    => (bool) $i->is_damaged,
                        'purchase_rate' => (float) $i->purchase_rate,
                        'return_rate'   => (float) $i->return_rate,
                        'total'         => (float) $i->total,
                    ])->values()->all(),
                ];
            })->values();

            $returnedTotal = round((float) $returns->sum('total_amount'), 2);
            $invoice->setAttribute('returns', $returns->all());
            $invoice->setAttribute('returned_units', (int) $mine->sum('quantity'));
            $invoice->setAttribute('returned_total', $returnedTotal);
            $invoice->setAttribute('returned_purchase_value', round((float) $returns->sum('purchase_value'), 2));
            $invoice->setAttribute('net_total', round((float) $invoice->grand_total - $returnedTotal, 2));
        }
    }

    /**
     * A bill with goods already sent back can't be deleted — the return
     * would be left pointing at nothing. Cancel the return(s) first.
     */
    private function blockedByReturns(PurchaseInvoice $invoice): ?\Illuminate\Http\JsonResponse
    {
        $nos = \App\Models\PurchaseReturn::where('purchase_invoice_id', $invoice->id)
            ->where('is_cancelled', false)->pluck('return_no');
        if ($nos->isEmpty()) return null;
        return response()->json([
            'message' => 'Goods from this purchase were returned to the supplier (' . $nos->implode(', ')
                . '). Cancel the return first from Purchase Returns, then edit or delete this bill.',
        ], 422);
    }

    public function store(Request $request)
    {
        $user   = $request->user();
        $shopId = $user->hasFullAccess() ? $request->shop_id : $user->shop_id;

        $this->resolveSupplierId($request);

        $data = $request->validate([
            'shop_id'            => $user->hasFullAccess() ? 'required|exists:shops,id' : 'nullable',
            'supplier_id'        => 'required|exists:suppliers,id',
            'purchase_date'      => 'required|date',
            'expected_delivery_date' => 'nullable|date',
            'received_at'        => 'nullable|date',
            'status'             => 'required|in:ordered,received',
            'bill_type'          => 'required|in:kaccha,pakka',
            'discount'           => 'nullable|numeric|min:0',
            'total_paid'         => 'nullable|numeric|min:0',
            'cgst_rate'          => 'nullable|numeric|min:0|max:100',
            'sgst_rate'          => 'nullable|numeric|min:0|max:100',
            'calculate_gst'      => 'nullable|boolean',
            'cash_discount'      => 'nullable|numeric|min:0',
            'is_cash_discount_on_bill' => 'nullable|boolean',
            'rounding_mode'      => 'nullable|in:auto,up,down,manual',
            'round_off'          => 'nullable|numeric',
            'cgst_amount'        => 'nullable|numeric',
            'sgst_amount'        => 'nullable|numeric',
            'is_gst_manual'      => 'nullable|boolean',
            'payment_method'     => 'nullable|string|max:50',
            'payment_lines'      => 'nullable|array|min:2',
            'payment_lines.*.payment_mode' => 'required_with:payment_lines|string',
            'payment_lines.*.amount'       => 'required_with:payment_lines|numeric|min:0.01',
            'gst_rounding_mode'  => 'nullable|in:exact,2pt,down,up',
            'notes'              => 'nullable|string',
            'items'              => 'required|array|min:1',
            'items.*.product_id' => 'nullable|exists:products,id',
            'items.*.apply_gst'  => 'nullable|boolean',
            'items.*.new_product_name' => 'nullable|string|max:255',
            'items.*.category_id'      => 'nullable|exists:categories,id',
            'items.*.brand_id'         => 'nullable|exists:brands,id',
            'items.*.quantity'   => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.selling_price' => 'nullable|numeric|min:0',
            'items.*.wholeseller_price' => 'nullable|numeric|min:0',
            // purchase_items.imei is a TEXT column, not varchar(255) — a bulk-quantity
            // row stores every unit's IMEI as one comma-separated string here, which
            // easily exceeds 255 chars once a row covers more than ~12 phones.
            'items.*.imei'       => 'nullable|string|max:20000',
            'items.*.ram'        => 'nullable|string|max:50',
            'items.*.storage'    => 'nullable|string|max:50',
            'items.*.color'      => 'nullable|string|max:50',
            'items.*.min_selling_price' => 'nullable|numeric|min:0',
            'items.*.max_selling_price' => 'nullable|numeric|min:0',
            'items.*.incentive_amount' => 'nullable|numeric|min:0',
            'items.*.trade_disc_pct'   => 'nullable|numeric|min:0|max:100',
            'items.*.cash_disc_pct'    => 'nullable|numeric|min:0|max:100',
            'items.*.calc_gst_rate'    => 'nullable|numeric|min:0|max:100',
            // Manual Rate rows — Rate (Ex. GST) / Rate (Incl. of Tax) typed
            // directly instead of derived from unit_price + discount% + GST%.
            'items.*.rate_ex_gst'      => 'nullable|numeric|min:0',
            'items.*.rate_incl_gst'    => 'nullable|numeric|min:0',
            'items.*.is_manual_rate'   => 'nullable|boolean',
            'items.*.subcategory'      => 'nullable|string|max:255',
            'items.*.location'         => 'nullable|string|max:255',
            'items.*.gst_rate'         => 'nullable|string|max:50',
            'items.*.warranty'         => 'nullable|string|max:255',
            'items.*.description'      => 'nullable|string',
            'items.*.brand_name'       => 'nullable|string|max:255',
            // Serial tracking for non-mobile products (earbuds, laptops...) and laptop processor
            'items.*.has_serial'       => 'nullable|boolean',
            'items.*.processor'        => 'nullable|string|max:100',
        ]);

        // A Manual Rate item is GST-exempt regardless of what the client sent
        // for apply_gst — force it here, before InvoiceService reads $data
        // to total the invoice, so a client bug or stale toggle can't sneak
        // a manually-typed row's amount into the GST-taxable base.
        $data['items'] = $this->forceManualRateGstExempt($data['items']);

        if (!\App\Services\TransactionService::paymentLinesSumMatches($data['payment_lines'] ?? null, (float) ($data['total_paid'] ?? 0))) {
            return response()->json(['message' => 'Split payment lines must add up to the amount paid'], 422);
        }

        if ($imeiError = $this->validateNoDuplicatePurchaseImei($data['items'])) {
            return $imeiError;
        }

        return DB::transaction(function () use ($data, $shopId, $user) {
            $calc = app(\App\Services\InvoiceService::class)->calculateTotals($data['items'], $data);
            $invoiceNo = 'PUR-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));

            $invoice = PurchaseInvoice::create(array_merge($calc, [
                'invoice_no'    => $invoiceNo,
                'supplier_id'   => $data['supplier_id'],
                'bill_type'     => $data['bill_type'] ?? 'kaccha',
                'shop_id'       => $shopId,
                'user_id'       => $user->id,
                'purchase_date' => $data['purchase_date'],
                'expected_delivery_date' => $data['expected_delivery_date'] ?? null,
                'status'        => $data['status'],
                'received_at'   => $data['status'] === 'received' ? ($data['received_at'] ?? now()) : null,
                'total_paid'    => $data['total_paid'] ?? 0,
                'notes'         => $data['notes'] ?? null,
                'payment_method'    => $data['payment_method'] ?? 'CASH',
                'gst_rounding_mode' => $data['gst_rounding_mode'] ?? '2pt',
            ]));

            $invoice->updatePaymentStatus();

            // Record Transaction using Service
            if ($invoice->total_paid > 0) {
                $itemNames = $this->itemNamesSummary($data['items']);
                $this->transactionService->recordForModel($invoice, [
                    'type'             => 'OUT',
                    'category'         => 'PURCHASE',
                    'payment_lines'    => $data['payment_lines'] ?? null,
                    'description'      => "Initial payment for Purchase Invoice #{$invoice->invoice_no}" . ($itemNames ? " [{$itemNames}]" : ''),
                    'entity_name'      => $invoice->supplier?->name,
                ]);
            }

            // Record separate Transaction for Cash Discount if not on bill
            if (isset($data['cash_discount']) && $data['cash_discount'] > 0 && !($data['is_cash_discount_on_bill'] ?? true)) {
                $this->transactionService->recordForModel($invoice, [
                    'type'             => 'IN', // Discount received is an incoming gain
                    'category'         => 'CASH_DISCOUNT',
                    'amount'           => $data['cash_discount'],
                    'description'      => "Cash discount (not on bill) for Purchase Invoice #{$invoice->invoice_no}",
                ]);
            }
            
            $createdProducts = []; // Track products created in this request
            foreach ($data['items'] as $item) {
                $productId = $item['product_id'];

                // ── Quick-Add Product Logic ──
                if (!$productId && !empty($item['new_product_name'])) {
                    // Check if we already created this product in this request
                    $existingInRequest = $createdProducts[$item['new_product_name']] ?? null;
                    
                    if ($existingInRequest) {
                        $productId = $existingInRequest;
                    } else {
                        $product = Product::create([
                            'name'           => $item['new_product_name'],
                            'category_id'    => $item['category_id'],
                            'brand_id'       => $item['brand_id'] ?? null,
                            'sku'            => 'AUTO-' . strtoupper(substr(uniqid(), -6)),
                            'purchase_price' => $item['unit_price'],
                            'selling_price'  => $item['selling_price'] ?? ($item['unit_price'] * 1.2),
                            'subcategory'    => $item['subcategory'] ?? null,
                            'location'       => $item['location'] ?? null,
                            'attributes'     => [
                                'ram'         => $item['ram'] ?? null,
                                'storage'     => $item['storage'] ?? null,
                                'color'       => $item['color'] ?? null,
                                'brand'       => $item['brand_name'] ?? null,
                                'gst_rate'    => $item['gst_rate'] ?? null,
                                'warranty'    => $item['warranty'] ?? null,
                                'description' => $item['description'] ?? null,
                                'has_serial'  => !empty($item['has_serial']) ? true : null,
                                'processor'   => $item['processor'] ?? null,
                            ],
                            'min_selling_price' => $item['min_selling_price'] ?? null,
                            'max_selling_price' => $item['max_selling_price'] ?? null,
                            'wholeseller_price' => $item['wholeseller_price'] ?? null,
                            'incentive_amount' => $item['incentive_amount'] ?? null,
                        ]);
                        $productId = $product->id;
                        $createdProducts[$item['new_product_name']] = $productId;
                    }
                } else if ($productId) {
                    // Update existing product prices
                    $p = Product::find($productId);
                    if ($p) {
                        $p->purchase_price = $item['unit_price'];
                        if (!empty($item['selling_price'])) {
                            $p->selling_price = $item['selling_price'];
                        }
                        if (isset($item['min_selling_price'])) $p->min_selling_price = $item['min_selling_price'];
                        if (isset($item['max_selling_price'])) $p->max_selling_price = $item['max_selling_price'];
                        if (isset($item['wholeseller_price'])) $p->wholeseller_price = $item['wholeseller_price'];
                        if (isset($item['incentive_amount']))  $p->incentive_amount  = $item['incentive_amount'];
                        if (isset($item['subcategory']))       $p->subcategory       = $item['subcategory'];
                        if (isset($item['location']))          $p->location          = $item['location'];
                        
                        $attrs = $p->attributes ?? [];
                        if (isset($item['ram']))         $attrs['ram']         = $item['ram'];
                        if (isset($item['storage']))     $attrs['storage']     = $item['storage'];
                        if (isset($item['color']))       $attrs['color']       = $item['color'];
                        if (isset($item['brand_name']))  $attrs['brand']       = $item['brand_name'];
                        if (isset($item['gst_rate']))    $attrs['gst_rate']    = $item['gst_rate'];
                        if (isset($item['warranty']))    $attrs['warranty']    = $item['warranty'];
                        if (isset($item['description'])) $attrs['description'] = $item['description'];
                        if (array_key_exists('has_serial', $item) && $item['has_serial'] !== null) $attrs['has_serial'] = (bool) $item['has_serial'];
                        if (isset($item['processor']))   $attrs['processor']   = $item['processor'];
                        $p->attributes = $attrs;
                        
                        $p->save();
                    }
                }

                $isManualRate = isset($item['is_manual_rate']) && filter_var($item['is_manual_rate'], FILTER_VALIDATE_BOOLEAN);

                PurchaseItem::create([
                    'purchase_invoice_id' => $invoice->id,
                    'product_id'          => $productId,
                    'imei'                => $item['imei'] ?? null,
                    'ram'                 => $item['ram'] ?? null,
                    'storage'             => $item['storage'] ?? null,
                    'color'               => $item['color'] ?? null,
                    'quantity'            => $item['quantity'],
                    'received_quantity'   => $data['status'] === 'received' ? $item['quantity'] : 0,
                    'damaged_quantity'    => 0,
                    'unit_price'          => $item['unit_price'],
                    'selling_price'       => $item['selling_price'] ?? null,
                    'wholeseller_price'   => $item['wholeseller_price'] ?? null,
                    'min_selling_price'   => $item['min_selling_price'] ?? null,
                    'max_selling_price'   => $item['max_selling_price'] ?? null,
                    'incentive_amount'    => $item['incentive_amount'] ?? null,
                    'total'               => $item['quantity'] * $item['unit_price'],
                    'trade_disc_pct'      => $item['trade_disc_pct'] ?? 0,
                    'cash_disc_pct'       => $item['cash_disc_pct'] ?? 0,
                    'calc_gst_rate'       => $item['calc_gst_rate'] ?? 0,
                    // A Manual Rate row is exempt from GST calculation regardless
                    // of what the client sent — the typed Rate (Incl. of Tax) is
                    // record-keeping only, not a tax computation input.
                    'apply_gst'           => $isManualRate ? false : (isset($item['apply_gst']) ? filter_var($item['apply_gst'], FILTER_VALIDATE_BOOLEAN) : null),
                    'rate_ex_gst'         => $item['rate_ex_gst'] ?? null,
                    'rate_incl_gst'       => $item['rate_incl_gst'] ?? null,
                    'is_manual_rate'      => $isManualRate,
                ]);

                // ── Update inventory ONLY if received ──
                if ($data['status'] === 'received') {
                    Inventory::addStock($shopId, $productId, $item['quantity']);
                }
            }
            // Send Purchase Notification (WhatsApp + Telegram)
            $supplierName = $invoice->supplier->name ?? 'Unknown Supplier';
            $itemsSummary = $this->itemNamesSummary($data['items']);
            $msg = "📦 *New Purchase*\n";
            $msg .= "Invoice: #{$invoice->invoice_no}\n";
            $msg .= "Supplier: {$supplierName}\n";
            if ($itemsSummary) $msg .= "Items: {$itemsSummary}\n";
            $msg .= "Amount: ₹" . number_format($invoice->grand_total, 2) . "\n";
            $msg .= "Paid: ₹" . number_format($invoice->total_paid, 2) . "\n";
            $msg .= "Status: " . strtoupper($invoice->status) . "\n";
            $msg .= "By: {$user->name}";
            $this->notifyOwner($msg);

            // Audit log
            ActivityLog::log('PURCHASE_CREATED', $user, "Purchase #{$invoice->invoice_no} created");

            return response()->json($invoice->load('items.product', 'supplier'), 201);
        });
    }

    public function update(Request $request, PurchaseInvoice $purchaseInvoice)
    {
        $user   = $request->user();
        if (!$user->hasFullAccess() && $purchaseInvoice->shop_id !== $user->shop_id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $this->resolveSupplierId($request);

        $data = $request->validate([
            'supplier_id'        => 'required|exists:suppliers,id',
            'purchase_date'      => 'required|date',
            'expected_delivery_date' => 'nullable|date',
            'received_at'        => 'nullable|date',
            'status'             => 'required|in:ordered,received',
            'bill_type'          => 'nullable|in:kaccha,pakka',
            'discount'           => 'nullable|numeric|min:0',
            'total_paid'         => 'nullable|numeric|min:0',
            'cgst_rate'          => 'nullable|numeric|min:0|max:100',
            'sgst_rate'          => 'nullable|numeric|min:0|max:100',
            'calculate_gst'      => 'nullable|boolean',
            'cash_discount'      => 'nullable|numeric|min:0',
            'is_cash_discount_on_bill' => 'nullable|boolean',
            'rounding_mode'      => 'nullable|in:auto,up,down,manual',
            'round_off'          => 'nullable|numeric',
            'cgst_amount'        => 'nullable|numeric',
            'sgst_amount'        => 'nullable|numeric',
            'is_gst_manual'      => 'nullable|boolean',
            'payment_method'     => 'nullable|string|max:50',
            'payment_lines'      => 'nullable|array|min:2',
            'payment_lines.*.payment_mode' => 'required_with:payment_lines|string',
            'payment_lines.*.amount'       => 'required_with:payment_lines|numeric|min:0.01',
            'gst_rounding_mode'  => 'nullable|in:exact,2pt,down,up',
            'notes'              => 'nullable|string',
            'items'              => 'required|array|min:1',
            'items.*.product_id' => 'nullable|exists:products,id',
            'items.*.apply_gst'  => 'nullable|boolean',
            'items.*.new_product_name' => 'nullable|string|max:255',
            'items.*.category_id'      => 'nullable|exists:categories,id',
            'items.*.brand_id'         => 'nullable|exists:brands,id',
            'items.*.quantity'   => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.selling_price' => 'nullable|numeric|min:0',
            'items.*.wholeseller_price' => 'nullable|numeric|min:0',
            // purchase_items.imei is a TEXT column, not varchar(255) — a bulk-quantity
            // row stores every unit's IMEI as one comma-separated string here, which
            // easily exceeds 255 chars once a row covers more than ~12 phones.
            'items.*.imei'       => 'nullable|string|max:20000',
            'items.*.ram'        => 'nullable|string|max:50',
            'items.*.storage'    => 'nullable|string|max:50',
            'items.*.color'      => 'nullable|string|max:50',
            'items.*.min_selling_price' => 'nullable|numeric|min:0',
            'items.*.max_selling_price' => 'nullable|numeric|min:0',
            'items.*.incentive_amount' => 'nullable|numeric|min:0',
            'items.*.trade_disc_pct'   => 'nullable|numeric|min:0|max:100',
            'items.*.cash_disc_pct'    => 'nullable|numeric|min:0|max:100',
            'items.*.calc_gst_rate'    => 'nullable|numeric|min:0|max:100',
            'items.*.rate_ex_gst'      => 'nullable|numeric|min:0',
            'items.*.rate_incl_gst'    => 'nullable|numeric|min:0',
            'items.*.is_manual_rate'   => 'nullable|boolean',
            'items.*.subcategory'      => 'nullable|string|max:255',
            'items.*.location'         => 'nullable|string|max:255',
            'items.*.gst_rate'         => 'nullable|string|max:50',
            'items.*.warranty'         => 'nullable|string|max:255',
            'items.*.description'      => 'nullable|string',
            'items.*.brand_name'       => 'nullable|string|max:255',
            // Serial tracking for non-mobile products (earbuds, laptops...) and laptop processor
            'items.*.has_serial'       => 'nullable|boolean',
            'items.*.processor'        => 'nullable|string|max:100',
        ]);

        $data['items'] = $this->forceManualRateGstExempt($data['items']);

        if (!\App\Services\TransactionService::paymentLinesSumMatches($data['payment_lines'] ?? null, (float) ($data['total_paid'] ?? 0))) {
            return response()->json(['message' => 'Split payment lines must add up to the amount paid'], 422);
        }

        if ($imeiError = $this->validateNoDuplicatePurchaseImei($data['items'], $purchaseInvoice->id)) {
            return $imeiError;
        }

        // Goods already sent back to the supplier must stay on the bill
        $returnService = app(\App\Services\PurchaseReturnService::class);
        $returnRows = $returnService->activeReturnItems($purchaseInvoice);
        if ($conflict = $returnService->editConflict($purchaseInvoice, $data, $returnRows)) {
            return response()->json(['message' => $conflict], 422);
        }

        try {
        return DB::transaction(function () use ($data, $purchaseInvoice, $returnService, $returnRows) {
            $shopId = $purchaseInvoice->shop_id;

            // ── Smart stock adjustment: compute per-product quantity snapshot BEFORE clearing items ──
            // We use a diff approach instead of full revert+reapply, because some units may already
            // be sold — a full removeStock() would fail with "Insufficient stock" for those units.
            $oldWasReceived = ($purchaseInvoice->status === 'received');

            // Build map: product_id => total old purchased qty (from this invoice)
            $oldQtyByProduct = [];
            if ($oldWasReceived) {
                foreach ($purchaseInvoice->items as $oldItem) {
                    $pid = $oldItem->product_id;
                    $oldQtyByProduct[$pid] = ($oldQtyByProduct[$pid] ?? 0) + $oldItem->quantity;
                }
            }

            // 2. Clear old items
            $purchaseInvoice->items()->delete();

            $calc = app(\App\Services\InvoiceService::class)->calculateTotals($data['items'], $data);

            $purchaseInvoice->update(array_merge($calc, [
                'supplier_id'   => $data['supplier_id'],
                'bill_type'     => $data['bill_type'] ?? $purchaseInvoice->bill_type,
                'purchase_date' => $data['purchase_date'],
                'expected_delivery_date' => $data['expected_delivery_date'] ?? null,
                'status'        => $data['status'],
                'received_at'   => $data['status'] === 'received' ? ($data['received_at'] ?? $purchaseInvoice->received_at ?? now()) : null,
                'total_paid'    => $data['total_paid'] ?? $purchaseInvoice->total_paid,
                'notes'         => $data['notes'] ?? null,
                'payment_method'    => $data['payment_method'] ?? $purchaseInvoice->payment_method,
                'gst_rounding_mode' => $data['gst_rounding_mode'] ?? $purchaseInvoice->gst_rounding_mode,
            ]));
            $purchaseInvoice->updatePaymentStatus();

            // Delete old transactions individually so Eloquent delete events fire
            $oldTransactions = \App\Models\Transaction::where('entity_type', get_class($purchaseInvoice))
                ->where('entity_id', $purchaseInvoice->id)
                ->whereIn('category', ['PURCHASE', 'CASH_DISCOUNT'])
                ->get();
            foreach ($oldTransactions as $tx) {
                $tx->delete();
            }

            // Record updated Transaction using Service if total_paid > 0
            if ($purchaseInvoice->total_paid > 0) {
                $itemNames = $this->itemNamesSummary($data['items']);
                $this->transactionService->recordForModel($purchaseInvoice, [
                    'type'             => 'OUT',
                    'category'         => 'PURCHASE',
                    'amount'           => $purchaseInvoice->total_paid,
                    'payment_lines'    => $data['payment_lines'] ?? null,
                    'description'      => "Initial payment for Purchase Invoice #{$purchaseInvoice->invoice_no}" . ($itemNames ? " [{$itemNames}]" : ''),
                    'entity_name'      => $purchaseInvoice->supplier?->name,
                ]);
            }

            // Record separate Transaction for Cash Discount if not on bill
            if (isset($data['cash_discount']) && $data['cash_discount'] > 0 && !($data['is_cash_discount_on_bill'] ?? true)) {
                $this->transactionService->recordForModel($purchaseInvoice, [
                    'type'             => 'IN',
                    'category'         => 'CASH_DISCOUNT',
                    'amount'           => $data['cash_discount'],
                    'description'      => "Cash discount (not on bill) for Purchase Invoice #{$purchaseInvoice->invoice_no}",
                ]);
            }

            $newIsReceived = ($data['status'] === 'received');

            // Build map: product_id => total new purchased qty (from submitted items)
            $newQtyByProduct = [];
            if ($newIsReceived) {
                foreach ($data['items'] as $item) {
                    $pid = $item['product_id'] ?? null;
                    if ($pid) {
                        $newQtyByProduct[$pid] = ($newQtyByProduct[$pid] ?? 0) + $item['quantity'];
                    }
                }
            }

            $createdProducts = [];
            // 4. Create new items
            foreach ($data['items'] as $item) {
                $productId = $item['product_id'];

                if (!$productId && !empty($item['new_product_name'])) {
                    $existingInRequest = $createdProducts[$item['new_product_name']] ?? null;

                    if ($existingInRequest) {
                        $productId = $existingInRequest;
                    } else {
                        $product = Product::create([
                            'name'           => $item['new_product_name'],
                            'category_id'    => $item['category_id'],
                            'brand_id'       => $item['brand_id'] ?? null,
                            'sku'            => 'AUTO-' . strtoupper(substr(uniqid(), -6)),
                            'purchase_price' => $item['unit_price'],
                            'selling_price'  => $item['selling_price'] ?? ($item['unit_price'] * 1.2),
                            'subcategory'    => $item['subcategory'] ?? null,
                            'location'       => $item['location'] ?? null,
                            'attributes'     => [
                                'ram'         => $item['ram'] ?? null,
                                'storage'     => $item['storage'] ?? null,
                                'color'       => $item['color'] ?? null,
                                'brand'       => $item['brand_name'] ?? null,
                                'gst_rate'    => $item['gst_rate'] ?? null,
                                'warranty'    => $item['warranty'] ?? null,
                                'description' => $item['description'] ?? null,
                                'has_serial'  => !empty($item['has_serial']) ? true : null,
                                'processor'   => $item['processor'] ?? null,
                            ],
                            'min_selling_price' => $item['min_selling_price'] ?? null,
                            'max_selling_price' => $item['max_selling_price'] ?? null,
                            'wholeseller_price' => $item['wholeseller_price'] ?? null,
                            'incentive_amount' => $item['incentive_amount'] ?? null,
                        ]);
                        $productId = $product->id;
                        $createdProducts[$item['new_product_name']] = $productId;
                        // Track new product qty for diff
                        if ($newIsReceived) {
                            $newQtyByProduct[$productId] = ($newQtyByProduct[$productId] ?? 0) + $item['quantity'];
                        }
                    }
                } else if ($productId) {
                    $p = Product::find($productId);
                    if ($p) {
                        $p->purchase_price = $item['unit_price'];
                        if (!empty($item['selling_price'])) {
                            $p->selling_price = $item['selling_price'];
                        }
                        if (isset($item['min_selling_price'])) $p->min_selling_price = $item['min_selling_price'];
                        if (isset($item['max_selling_price'])) $p->max_selling_price = $item['max_selling_price'];
                        if (isset($item['wholeseller_price'])) $p->wholeseller_price = $item['wholeseller_price'];
                        if (isset($item['incentive_amount']))  $p->incentive_amount  = $item['incentive_amount'];
                        if (isset($item['subcategory']))       $p->subcategory       = $item['subcategory'];
                        if (isset($item['location']))          $p->location          = $item['location'];

                        $attrs = $p->attributes ?? [];
                        if (isset($item['ram']))         $attrs['ram']         = $item['ram'];
                        if (isset($item['storage']))     $attrs['storage']     = $item['storage'];
                        if (isset($item['color']))       $attrs['color']       = $item['color'];
                        if (isset($item['brand_name']))  $attrs['brand']       = $item['brand_name'];
                        if (isset($item['gst_rate']))    $attrs['gst_rate']    = $item['gst_rate'];
                        if (isset($item['warranty']))    $attrs['warranty']    = $item['warranty'];
                        if (isset($item['description'])) $attrs['description'] = $item['description'];
                        if (array_key_exists('has_serial', $item) && $item['has_serial'] !== null) $attrs['has_serial'] = (bool) $item['has_serial'];
                        if (isset($item['processor']))   $attrs['processor']   = $item['processor'];
                        $p->attributes = $attrs;

                        $p->save();
                    }
                }

                $isManualRate = isset($item['is_manual_rate']) && filter_var($item['is_manual_rate'], FILTER_VALIDATE_BOOLEAN);

                PurchaseItem::create([
                    'purchase_invoice_id' => $purchaseInvoice->id,
                    'product_id'          => $productId,
                    'imei'                => $item['imei'] ?? null,
                    'ram'                 => $item['ram'] ?? null,
                    'storage'             => $item['storage'] ?? null,
                    'color'               => $item['color'] ?? null,
                    'quantity'            => $item['quantity'],
                    'received_quantity'   => $newIsReceived ? $item['quantity'] : 0,
                    'damaged_quantity'    => 0,
                    'unit_price'          => $item['unit_price'],
                    'selling_price'       => $item['selling_price'] ?? null,
                    'wholeseller_price'   => $item['wholeseller_price'] ?? null,
                    'min_selling_price'   => $item['min_selling_price'] ?? null,
                    'max_selling_price'   => $item['max_selling_price'] ?? null,
                    'incentive_amount'    => $item['incentive_amount'] ?? null,
                    'total'               => $item['quantity'] * $item['unit_price'],
                    'trade_disc_pct'      => $item['trade_disc_pct'] ?? 0,
                    'cash_disc_pct'       => $item['cash_disc_pct'] ?? 0,
                    'calc_gst_rate'       => $item['calc_gst_rate'] ?? 0,
                    'apply_gst'           => $isManualRate ? false : (isset($item['apply_gst']) ? filter_var($item['apply_gst'], FILTER_VALIDATE_BOOLEAN) : null),
                    'rate_ex_gst'         => $item['rate_ex_gst'] ?? null,
                    'rate_incl_gst'       => $item['rate_incl_gst'] ?? null,
                    'is_manual_rate'      => $isManualRate,
                ]);
            }

            // ── Apply stock adjustment using NET DIFF to avoid RuntimeException when items are sold ──
            // Collect all product IDs involved (union of old and new)
            $allProductIds = array_unique(array_merge(
                array_keys($oldQtyByProduct),
                array_keys($newQtyByProduct)
            ));

            foreach ($allProductIds as $pid) {
                $oldQty = $oldQtyByProduct[$pid] ?? 0;
                $newQty = $newQtyByProduct[$pid] ?? 0;
                $diff   = $newQty - $oldQty;

                if ($diff > 0) {
                    // More units purchased — add to stock
                    Inventory::addStock($shopId, $pid, $diff);
                } elseif ($diff < 0) {
                    // Fewer units — remove from stock, but only what's actually available
                    // (avoid crashing when some units are already sold)
                    $inventory = \App\Models\Inventory::where('shop_id', $shopId)
                        ->where('product_id', $pid)
                        ->first();
                    $canRemove = $inventory ? min(abs($diff), $inventory->stock) : 0;
                    if ($canRemove > 0) {
                        Inventory::removeStock($shopId, $pid, $canRemove);
                    }
                }
                // diff === 0: no change needed (same quantity, just updating IMEI/details)
            }

            // Handle transition: ordered → received (no old stock, now receiving)
            if (!$oldWasReceived && $newIsReceived) {
                foreach ($newQtyByProduct as $pid => $qty) {
                    Inventory::addStock($shopId, $pid, $qty);
                }
            }
            // Handle transition: received → ordered (had stock, now unreceiving)
            if ($oldWasReceived && !$newIsReceived) {
                foreach ($oldQtyByProduct as $pid => $oldQty) {
                    $inventory = \App\Models\Inventory::where('shop_id', $shopId)
                        ->where('product_id', $pid)->first();
                    $canRemove = $inventory ? min($oldQty, $inventory->stock) : 0;
                    if ($canRemove > 0) {
                        Inventory::removeStock($shopId, $pid, $canRemove);
                    }
                }
            }

            // Take the returned units off the rebuilt lines again
            $returnService->reapplyAfterEdit($purchaseInvoice, $returnRows);

            return response()->json($purchaseInvoice->load('items.product'));
        });
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Mark a purchase order as Received → add items to inventory
     */
    public function markReceived(Request $request, PurchaseInvoice $purchaseInvoice)
    {
        $user = $request->user();
        if (! $user->hasFullAccess() && $purchaseInvoice->shop_id !== $user->shop_id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if ($purchaseInvoice->status === 'received') {
            return response()->json(['message' => 'Order is already marked as received.'], 422);
        }

        $data = $request->validate([
            'received_at' => 'nullable|date',
            'items' => 'required|array',
            'items.*.id' => 'required|exists:purchase_items,id',
            'items.*.received_quantity' => 'required|integer|min:0',
            'items.*.damaged_quantity' => 'required|integer|min:0',
        ]);

        return DB::transaction(function () use ($purchaseInvoice, $data) {
            $purchaseInvoice->update([
                'status'      => 'received', 
                'received_at' => $data['received_at'] ?? now()
            ]);

            foreach ($data['items'] as $itemData) {
                $item = PurchaseItem::find($itemData['id']);
                if ($item && $item->purchase_invoice_id === $purchaseInvoice->id) {
                    $item->update([
                        'received_quantity' => $itemData['received_quantity'],
                        'damaged_quantity'  => $itemData['damaged_quantity'],
                    ]);

                    $netQuantity = $itemData['received_quantity'] - $itemData['damaged_quantity'];
                    if ($netQuantity > 0) {
                        Inventory::addStock($purchaseInvoice->shop_id, $item->product_id, $netQuantity);
                    }
                }
            }

            return response()->json([
                'message' => 'Order marked as received. Stock has been added to inventory (excluding damaged items).',
                'invoice' => $purchaseInvoice->load('items.product'),
            ]);
        });
    }

    public function addPayment(Request $request, PurchaseInvoice $purchaseInvoice)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'notes'  => 'nullable|string'
        ]);

        $purchaseInvoice->total_paid += $data['amount'];
        $purchaseInvoice->updatePaymentStatus();

        // Record Transaction using Service
        $itemNames = $purchaseInvoice->items()->with('product')->get()
            ->map(fn($it) => ($it->product->name ?? 'Unknown') . ($it->quantity > 1 ? " (x{$it->quantity})" : ''))
            ->implode(', ');
        $this->transactionService->recordForModel($purchaseInvoice, [
            'type'             => 'OUT',
            'category'         => 'PURCHASE',
            'amount'           => $data['amount'],
            'description'      => "Partial payment for Purchase Invoice #{$purchaseInvoice->invoice_no}" . ($itemNames ? " [{$itemNames}]" : ''),
            'entity_name'      => $purchaseInvoice->supplier?->name,
        ]);

        return response()->json([
            'message' => 'Payment recorded successfully',
            'invoice' => $purchaseInvoice->load('supplier', 'user', 'items.product')
        ]);
    }

    public function show(Request $request, PurchaseInvoice $purchaseInvoice)
    {
        $user = $request->user();
        if (! $user->hasFullAccess() && $purchaseInvoice->shop_id !== $user->shop_id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $purchaseInvoice->load('supplier', 'user', 'items.product.category');
        $this->attachReturnedQuantities(collect([$purchaseInvoice]));
        foreach ($purchaseInvoice->items as $item) {
            $item->setRelation('invoice', $purchaseInvoice);
            $item->setAttribute('cost_incl_gst', $item->costInclGst());
        }
        return new PurchaseInvoiceResource($purchaseInvoice);
    }

    public function destroy(Request $request, PurchaseInvoice $purchaseInvoice)
    {
        $user = $request->user();
        if (! $user->hasFullAccess() && $purchaseInvoice->shop_id !== $user->shop_id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if ($blocked = $this->blockedByReturns($purchaseInvoice)) return $blocked;

        return DB::transaction(function () use ($purchaseInvoice, $user) {
            // Only reverse stock if it was already received
            if ($purchaseInvoice->status === 'received') {
                foreach ($purchaseInvoice->items as $item) {
                    Inventory::removeStock($purchaseInvoice->shop_id, $item->product_id, $item->quantity);
                }
            }
            // Delete associated transactions in a loop so Eloquent events fire
            $transactions = \App\Models\Transaction::where('entity_type', get_class($purchaseInvoice))
                ->where('entity_id', $purchaseInvoice->id)
                ->get();
            foreach ($transactions as $tx) {
                $tx->delete();
            }

            // PurchaseInvoice uses SoftDeletes — a soft delete never fires the DB's
            // ON DELETE CASCADE, so purchase_items (which has no soft-delete of its
            // own) would otherwise be left dangling forever, still referencing their
            // product via a real foreign key (the same bug already fixed for sales).
            // Only cancelled returns can be left here (an active one blocks the
            // delete above) — they still point at these lines, so they go too.
            \App\Models\PurchaseReturn::where('purchase_invoice_id', $purchaseInvoice->id)
                ->where('is_cancelled', true)->get()->each->delete();
            $purchaseInvoice->items()->delete();
            $purchaseInvoice->delete();
            // Audit log
            ActivityLog::log('PURCHASE_DELETED', $user, "Purchase #{$purchaseInvoice->invoice_no} deleted");

            $this->notifyOwner(
                "🗑️ *Purchase Deleted*\nInvoice: #{$purchaseInvoice->invoice_no}\nSupplier: " . ($purchaseInvoice->supplier->name ?? 'Unknown') .
                "\nAmount: ₹" . number_format($purchaseInvoice->grand_total, 2) . "\nBy: {$user->name}"
            );

            return response()->json(['message' => 'Purchase order deleted.']);
        });
    }

    public function pendingStocks(Request $request)
    {
        $user = $request->user();
        $shopId = $user->hasFullAccess() ? $request->shop_id : $user->shop_id;
        if ($user->hasFullAccess() && !$shopId) $shopId = 1;

        $query = PurchaseItem::with(['product.category', 'product.brand', 'invoice.supplier'])
            ->whereHas('invoice', function ($q) use ($shopId, $request) {
                $q->where('status', 'ordered');
                if ($shopId) $q->where('shop_id', $shopId);
                
                // Add filters if present
                if ($request->search) {
                    $q->where('invoice_no', 'like', "%{$request->search}%");
                }
                if ($request->imei) {
                    $q->where('imei', 'like', "%{$request->imei}%");
                }
            })
            ->whereHas('product', function ($q) use ($request) {
                if ($request->category_id) {
                    $q->where('category_id', $request->category_id);
                } elseif ($request->category_group === 'other') {
                    $q->whereNotIn('category_id', [1, 2]);
                } elseif ($request->category_group === 'old_mobile') {
                    $q->where('category_id', 2);
                } else {
                    $q->where('category_id', 1);
                }
                if ($request->search) {
                    $q->where('name', 'like', "%{$request->search}%");
                }
                if ($request->model) $q->where('name', 'like', "%{$request->model}%");
            });

        // Add attribute filters
        if ($request->color) $query->where('color', 'like', "%{$request->color}%");
        if ($request->ram) $query->where('ram', 'like', "%{$request->ram}%");
        if ($request->storage) $query->where('storage', 'like', "%{$request->storage}%");

        $items = $query->get();

        // If grouping is requested (default should probably be true for consistency)
        if ($request->group_by_config !== 'false') {
            $items = $items->groupBy(function($item) {
                return $item->product_id . '-' . $item->ram . '-' . $item->storage . '-' . $item->color;
            })->map(function($group) {
                $first = $group->first();
                return [
                    'id' => 'group_' . $first->id,
                    'product_id' => $first->product_id,
                    'product' => $first->product,
                    'ram' => $first->ram,
                    'storage' => $first->storage,
                    'color' => $first->color,
                    'quantity' => $group->sum('quantity'),
                    'invoice' => $first->invoice,
                    'is_grouped' => true
                ];
            })->values();
        } else {
            // Expand individual items if they have multiple IMEIs
            $expanded = [];
            foreach ($items as $item) {
                $imeis = $item->imei ? array_map('trim', explode(',', $item->imei)) : [null];
                foreach ($imeis as $index => $imei) {
                    $expanded[] = [
                        'id' => 'pending_' . $item->id . '_' . $index,
                        'product_id' => $item->product_id,
                        'product' => $item->product,
                        'ram' => $item->ram,
                        'storage' => $item->storage,
                        'color' => $item->color,
                        'quantity' => 1,
                        'imei' => $imei,
                        'invoice' => $item->invoice,
                        'is_grouped' => false
                    ];
                }
            }
            $items = $expanded;
        }

        return response()->json($items);
    }

    public function getUniqueImeis(Request $request)
    {
        $user = $request->user();
        $shopId = $user->hasFullAccess() ? $request->shop_id : $user->shop_id;
        
        $query = PurchaseItem::whereNotNull('imei')->where('imei', '!=', '');
        
        if ($shopId) {
            $query->whereHas('invoice', fn($q) => $q->where('shop_id', $shopId));
        }

        $imeis = $query->pluck('imei')->flatMap(function($item) {
            return array_map('trim', explode(',', $item));
        })->unique()->sort()->values();

        return response()->json($imeis);
    }

    public function backup(Request $request)
    {
        $query = PurchaseInvoice::with('items');
        
        if ($request->start_date) $query->where('purchase_date', '>=', $request->start_date);
        if ($request->end_date)   $query->where('purchase_date', '<=', $request->end_date);
        
        $invoices = $query->get();
        $data = [
            'type' => 'PURCHASE_BACKUP',
            'timestamp' => now()->toDateTimeString(),
            'purchase_invoices' => $invoices
        ];

        $filename = "purchase_backup_" . ($request->start_date ? "{$request->start_date}_to_{$request->end_date}" : "full") . "_" . date('Ymd_His') . ".json";
        
        return response()->json($data)
            ->header('Content-Disposition', "attachment; filename=\"$filename\"");
    }

    public function restoreBackup(Request $request)
    {
        if (!$request->user()->hasFullAccess()) return response()->json(['message' => 'Unauthorized'], 403);
        
        $request->validate(['backup_file' => 'required|file|mimetypes:application/json,text/plain']);
        $data = json_decode(file_get_contents($request->file('backup_file')->getRealPath()), true);
        
        if (!isset($data['purchase_invoices'])) return response()->json(['message' => 'Invalid backup format'], 422);

        DB::beginTransaction();
        try {
            foreach ($data['purchase_invoices'] as $invData) {
                $items = $invData['items'] ?? [];
                unset($invData['items'], $invData['supplier'], $invData['user']);
                
                // Ensure ID preservation or mapping if needed
                // For simplicity, we'll use updateOrInsert by invoice_no or ID
                $invoice = PurchaseInvoice::updateOrCreate(['id' => $invData['id']], $invData);
                
                foreach ($items as $itemData) {
                    unset($itemData['product']);
                    PurchaseItem::updateOrCreate(['id' => $itemData['id']], $itemData);
                }
            }
            DB::commit();
            return response()->json(['message' => 'Purchase backup restored successfully']);
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->errorResponse($e, 'Restore failed');
        }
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
                    }
                    $request->merge(['supplier_id' => $supplier->id]);
                }
            }
        }
    }

    /**
     * "VIVO Y11 (x2), SAMSUNG A14" style summary of what's actually in the
     * purchase, for use in ledger/transaction narrations — otherwise a
     * supplier's Entity Ledger shows a payment with no indication of what it
     * was for. Takes the raw items array from the request rather than a
     * loaded relation, since store()/update() record the transaction before
     * new "quick-add" products in the same request necessarily have an id.
     */
    private function itemNamesSummary(array $items): string
    {
        $productIds = collect($items)->pluck('product_id')->filter()->unique();
        $names = $productIds->isNotEmpty()
            ? Product::whereIn('id', $productIds)->pluck('name', 'id')
            : collect();

        return collect($items)->map(function ($item) use ($names) {
            $name = $names[$item['product_id'] ?? null] ?? ($item['new_product_name'] ?? 'Unknown');
            $qty  = (int) ($item['quantity'] ?? 1);
            return $qty > 1 ? "{$name} (x{$qty})" : $name;
        })->implode(', ');
    }

    /**
     * Blocks a purchase from recording an IMEI that already belongs to a
     * DIFFERENT product's purchase item, unless that other unit was already
     * sold (a genuine repurchase/buyback). Without this, two Product rows can
     * end up representing the same physical phone (e.g. two "S2 5G" rows) —
     * the sale then gets linked to one of them while the other keeps showing
     * the same IMEI as available forever, since nothing connects them.
     * $excludePurchaseInvoiceId is passed by update() so a re-save of the
     * SAME invoice's own items isn't flagged as a conflict with itself.
     */
    /**
     * A Manual Rate item's Rate (Incl. of Tax) is a typed number for record
     * keeping, not a tax computation — force apply_gst false for it here so
     * every downstream consumer of $data['items'] (InvoiceService's GST
     * total, the stored PurchaseItem row) agrees, regardless of what the
     * client sent.
     */
    private function forceManualRateGstExempt(array $items): array
    {
        return array_map(function ($item) {
            if (isset($item['is_manual_rate']) && filter_var($item['is_manual_rate'], FILTER_VALIDATE_BOOLEAN)) {
                $item['apply_gst'] = false;
            }
            return $item;
        }, $items);
    }

    private function validateNoDuplicatePurchaseImei(array $items, ?int $excludePurchaseInvoiceId = null)
    {
        $matchesImei = function (?string $stored, string $imei): bool {
            if (!$stored) return false;
            return in_array($imei, array_map('trim', explode(',', $stored)), true);
        };

        foreach ($items as $item) {
            if (empty($item['imei'])) continue;
            $ownProductId = $item['product_id'] ?? null;
            $tokens = array_filter(array_map('trim', explode(',', $item['imei'])));

            foreach ($tokens as $imeiToken) {
                if ($imeiToken === '') continue;

                $conflict = PurchaseItem::where('imei', 'LIKE', "%{$imeiToken}%")
                    ->when($ownProductId, fn ($q) => $q->where('product_id', '!=', $ownProductId))
                    ->when($excludePurchaseInvoiceId, fn ($q) => $q->where('purchase_invoice_id', '!=', $excludePurchaseInvoiceId))
                    ->with('product:id,name')
                    ->get(['id', 'product_id', 'purchase_invoice_id', 'imei'])
                    ->first(fn ($pi) => $matchesImei($pi->imei, $imeiToken));

                if (!$conflict) continue;

                $alreadySoldElsewhere = \App\Models\SaleItem::where('product_id', $conflict->product_id)
                    ->where('imei', $imeiToken)
                    ->whereHas('invoice', fn ($q) => $q->where('is_cancelled', false))
                    ->exists();

                if ($alreadySoldElsewhere) continue; // legitimate repurchase — allow

                $conflictName = $conflict->product->name ?? 'another product';
                return response()->json([
                    'message' => "IMEI {$imeiToken} is already recorded under \"{$conflictName}\" (purchase item #{$conflict->id}). Select that product instead of quick-adding a duplicate, or check for a typo.",
                ], 422);
            }
        }

        return null;
    }
}
