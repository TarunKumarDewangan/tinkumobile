<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseItem extends Model
{
    use \App\Traits\MirrorsToSupabase;

    public $timestamps = false;
    protected $fillable = ['purchase_invoice_id', 'product_id', 'current_shop_id', 'imei', 'ram', 'storage', 'color', 'quantity', 'received_quantity', 'damaged_quantity', 'unit_price', 'selling_price', 'wholeseller_price', 'min_selling_price', 'max_selling_price', 'incentive_amount', 'total', 'trade_disc_pct', 'cash_disc_pct', 'calc_gst_rate', 'apply_gst', 'rate_ex_gst', 'rate_incl_gst', 'is_manual_rate'];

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

        // Every item starts out "currently at" the shop that bought it. Only a
        // Stock Transfer ever changes this afterward — every other creation path
        // (regular purchases, opening stock, etc.) gets this for free without
        // having to be touched.
        static::creating(function ($model) {
            if (!$model->current_shop_id && $model->purchase_invoice_id) {
                $model->current_shop_id = PurchaseInvoice::find($model->purchase_invoice_id)?->shop_id;
            }
        });
    }

    public function invoice(): BelongsTo { return $this->belongsTo(PurchaseInvoice::class, 'purchase_invoice_id'); }

    /** Eager-load this with a purchase item to work out costInclGst() without extra queries. */
    public const GST_WITH = ['invoice.items:id,purchase_invoice_id,quantity,unit_price,apply_gst'];

    /**
     * What one piece on this line really cost: its rate (after trade/cash
     * discount, ex-GST) plus its share of the bill's GST. The share is the
     * bill's actual CGST+SGST over its GST-taxable lines, so a bill with a
     * hand-typed GST amount, or no GST at all, comes out right too.
     */
    public function costInclGst(): float
    {
        $rate = (float) $this->unit_price;
        $inv = $this->invoice;
        $taxed = fn($i) => $i->apply_gst === null || (bool) $i->apply_gst; // not set = taxed (as InvoiceService)
        if (!$inv || !$inv->calculate_gst || !$taxed($this)) return round($rate, 2);

        $gst = (float) $inv->cgst_amount + (float) $inv->sgst_amount;
        $base = $inv->items->filter($taxed)->sum(fn($i) => (float) $i->quantity * (float) $i->unit_price);
        if ($gst <= 0 || $base <= 0) return round($rate, 2);
        return round($rate * (1 + $gst / $base), 2);
    }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function currentShop(): BelongsTo { return $this->belongsTo(Shop::class, 'current_shop_id'); }
}
