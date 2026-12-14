<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleItem extends Model
{
    public $timestamps = false;
    protected $fillable = [
        'sale_invoice_id', 'product_id', 'imei', 'ram', 'storage', 'color', 'description', 
        'quantity', 'unit_price', 'total', 'apply_gst'
    ];

    protected $casts = [
        'apply_gst' => 'boolean',
    ];

    /** Eager-load this with a sale item to work out priceExGst() without extra queries. */
    public const GST_WITH = ['invoice.items:id,sale_invoice_id,quantity,unit_price,apply_gst'];

    /**
     * The sale price of one piece without GST. Sale prices are GST-inclusive;
     * the bill's actual CGST+SGST is shared across its taxed lines, so a bill
     * with a hand-typed GST amount, or no GST (kaccha), comes out right too.
     */
    public function priceExGst(): float
    {
        $price = (float) $this->unit_price;
        $inv = $this->invoice;
        $taxed = fn($i) => $i->apply_gst === null || (bool) $i->apply_gst;
        if (!$inv || !$inv->calculate_gst || !$taxed($this)) return round($price, 2);

        $gst = (float) $inv->cgst_amount + (float) $inv->sgst_amount;
        $taxedTotal = $inv->items->filter($taxed)->sum(fn($i) => (float) $i->quantity * (float) $i->unit_price);
        if ($gst <= 0 || $taxedTotal <= 0) return round($price, 2);
        return round($price * (1 - $gst / $taxedTotal), 2);
    }

    /**
     * This line's share (per unit) of the bill's discounts — the extra
     * discount and the cash discount, shown on the receipt or not — split by
     * line value. The shop gives it up in full, so profit drops by all of it.
     */
    public function discountPerUnit(): float
    {
        $inv = $this->invoice;
        if (!$inv) return 0.0;
        $discount = (float) $inv->discount + (float) $inv->cash_discount;
        if ($discount <= 0) return 0.0;
        $total = $inv->items->sum(fn($i) => (float) $i->quantity * (float) $i->unit_price);
        if ($total <= 0) return 0.0;
        return round($discount * (float) $this->unit_price / $total, 2);
    }

    protected static function boot()
    {
        parent::boot();

        $sanitize = function ($model) {
            $clean = function ($str) {
                if (is_null($str)) return null;
                $str = preg_replace('/[\x{00A0}\x{200B}\s]+/u', ' ', $str);
                return trim($str);
            };

            if (isset($model->color)) $model->color = $clean($model->color);
            if (isset($model->ram)) $model->ram = $clean($model->ram);
            if (isset($model->storage)) $model->storage = $clean($model->storage);
            if (isset($model->imei)) {
                $model->imei = implode(',', array_filter(array_map($clean, explode(',', $model->imei))));
            }
        };

        static::creating($sanitize);
        static::updating($sanitize);
    }

    public function invoice(): BelongsTo { return $this->belongsTo(SaleInvoice::class, 'sale_invoice_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function incentive() { return $this->hasOne(EmployeeIncentive::class); }
}
