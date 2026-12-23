<?php

namespace App\Models;

use App\Traits\PostsToLedger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Goods sent back to the supplier of a purchase bill. Posts one debit to the
 * supplier's account (PURCHASE_RETURN) — what we owe them goes down by the
 * return amount. A cancelled return posts nothing.
 */
class PurchaseReturn extends Model
{
    use PostsToLedger;

    protected $fillable = [
        'return_no', 'shop_id', 'purchase_invoice_id', 'supplier_id', 'accounting_entity_id', 'user_id',
        'return_date', 'purchase_value', 'total_amount', 'refund_amount', 'refund_mode', 'notes',
        'is_cancelled', 'cancelled_at', 'cancelled_by',
    ];

    protected $casts = [
        'return_date'    => 'date',
        'purchase_value' => 'float',
        'total_amount'   => 'float',
        'refund_amount'  => 'float',
        'is_cancelled'   => 'boolean',
        'cancelled_at'   => 'datetime',
    ];

    /** Payment modes a supplier can refund in (the same ones a purchase is paid in). */
    public const REFUND_MODES = ['CASH', 'UPI', 'BANK_TRANSFER', 'CARD', 'CHEQUE'];

    public static function nextReturnNo(): string
    {
        $prefix = 'PRN-' . now()->format('Ymd') . '-';
        do {
            $no = $prefix . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
        } while (self::where('return_no', $no)->exists());
        return $no;
    }

    protected function getLedgerData(): ?array
    {
        if ($this->is_cancelled || !$this->accounting_entity_id || $this->total_amount <= 0) return null;

        $invoiceNo = $this->purchaseInvoice?->invoice_no;
        $lines = $this->items()->with('product:id,name')->get()
            ->groupBy(fn($i) => $i->product_id . '|' . $i->return_rate . '|' . $i->purchase_rate)
            ->map(function ($g) {
                $first = $g->first();
                $qty = $g->sum('quantity');
                $text = $qty . '× ' . ($first->product->name ?? 'Item') . ' @ ₹' . number_format($first->return_rate, 0);
                if (abs($first->return_rate - $first->purchase_rate) > 0.004) {
                    $text .= ' (bought @ ₹' . number_format($first->purchase_rate, 0) . ')';
                }
                return $text;
            })->implode(', ');

        return [
            'entity_id'   => $this->accounting_entity_id,
            'date'        => $this->return_date,
            'voucher_type'=> 'PURCHASE_RETURN',
            'particulars' => "Purchase Return #{$this->return_no}" . ($invoiceNo ? " against #{$invoiceNo}" : '') . ($lines ? ": {$lines}" : ''),
            'debit'       => $this->total_amount,
            'credit'      => 0,
            'user_id'     => $this->user_id,
            'shop_id'     => $this->shop_id,
        ];
    }

    /** The supplier's ledger account: the bill's own account, then the supplier's linked one, then by name. */
    public static function supplierEntityId(PurchaseInvoice $invoice): ?int
    {
        if ($invoice->accounting_entity_id) return (int) $invoice->accounting_entity_id;
        $supplier = $invoice->supplier;
        if (!$supplier) return null;
        $entity = Entity::where('relation_type', Supplier::class)->where('relation_id', $supplier->id)->first()
            ?? Entity::where('name', $supplier->name)->first();
        return $entity?->id;
    }

    public function items(): HasMany { return $this->hasMany(PurchaseReturnItem::class); }
    public function purchaseInvoice(): BelongsTo { return $this->belongsTo(PurchaseInvoice::class); }
    public function supplier(): BelongsTo { return $this->belongsTo(Supplier::class); }
    public function shop(): BelongsTo { return $this->belongsTo(Shop::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'entity_id')->where('entity_type', self::class);
    }
}
