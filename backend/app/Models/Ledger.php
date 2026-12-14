<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Ledger extends Model
{
    use \Illuminate\Database\Eloquent\SoftDeletes;

    protected $fillable = [
        'entity_id',
        'shop_id',
        'user_id',
        'date',
        'voucher_type',
        'voucher_id',
        'particulars',
        'debit',
        'credit'
    ];

    protected $casts = [
        'date' => 'date',
        'debit' => 'float',
        'credit' => 'float',
    ];

    /**
     * A sale's cash discount is stored as its own SALE_DISCOUNT credit row
     * (so every balance sums correctly), but people see one line per bill:
     * fold each discount row into its sale row — net amount, and the
     * discount named in the narration. Works on an in-memory collection;
     * a discount row whose sale row isn't in the collection stays as is.
     */
    public static function foldSaleDiscounts($ledgers)
    {
        $sales = [];
        foreach ($ledgers as $l) {
            if ($l->voucher_type === 'SALE') $sales[$l->voucher_id . ':' . $l->entity_id] = $l;
        }
        return $ledgers->reject(function ($l) use ($sales) {
            if ($l->voucher_type !== 'SALE_DISCOUNT') return false;
            $sale = $sales[$l->voucher_id . ':' . $l->entity_id] ?? null;
            if (!$sale) return false;
            $amount = (float) $l->credit - (float) $l->debit;
            $gross = (float) $sale->debit;
            $sale->debit = round($gross - $amount, 2);
            $sale->particulars = $sale->particulars . ' · Bill ₹' . number_format($gross, 0)
                . ' − Cash discount ₹' . number_format($amount, 0);
            return true;
        })->values();
    }

    public function entity()
    {
        return $this->belongsTo(Entity::class);
    }

    public function shop()
    {
        return $this->belongsTo(Shop::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
