<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

use App\Traits\RecordsTransactions;

class OldMobilePurchase extends Model
{
    use RecordsTransactions, \App\Traits\MirrorsToSupabase;
    protected $fillable = [
        'shop_id', 'customer_id', 'product_id', 'model_name', 'imei', 'ram', 'storage', 'color', 'purchase_price', 'selling_price', 'is_exchange', 'exchange_credit_mode', 'exchange_credit_amount', 'pay_later', 'paid_now_amount', 'condition_note', 'purchase_date', 'user_id', 'batch_id',
        'exchange_issue_resolved_at', 'exchange_issue_resolution', 'exchange_issue_note', 'exchange_issue_resolved_by',
    ];

    protected $casts = [
        'is_exchange' => 'boolean',
        'pay_later' => 'boolean',
        'purchase_price' => 'decimal:2',
        'selling_price' => 'decimal:2',
        'exchange_credit_amount' => 'decimal:2',
        'paid_now_amount' => 'decimal:2',
        'exchange_issue_resolved_at' => 'datetime',
    ];

    public function shop(): BelongsTo { return $this->belongsTo(Shop::class); }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function exchangeIssueResolvedBy(): BelongsTo { return $this->belongsTo(User::class, 'exchange_issue_resolved_by'); }

    /** How much of the price is exchange credit (null amount = the full price). */
    public function creditAmount(): float
    {
        if (!$this->is_exchange) return 0.0;
        return min((float) ($this->exchange_credit_amount ?? $this->purchase_price), (float) $this->purchase_price);
    }

    /** Credit this purchase parks in the customer's wallet (Reserve mode only). */
    public function reservedCredit(): float
    {
        return $this->exchange_credit_mode === 'reserve' && $this->customer_id ? $this->creditAmount() : 0.0;
    }

    /** Ledger leg: what the shop owes the seller for this phone. */
    public function payableLeg(): array
    {
        return [
            'type'             => 'IN',
            'category'         => 'OLD_MOBILE_PURCHASE',
            'amount'           => (float) $this->purchase_price,
            'payment_mode'     => 'PAYABLE',
            'description'      => "Old mobile purchase (payable): {$this->model_name} from " . ($this->customer->name ?? 'Customer'),
            'transaction_date' => $this->purchase_date,
            'shop_id'          => $this->shop_id,
        ];
    }

    /** Ledger leg: that credit moved into the customer's wallet (Reserve mode). */
    public function walletLeg(): array
    {
        return [
            'type'             => 'OUT',
            'category'         => 'OLD_MOBILE_EXCHANGE',
            'amount'           => $this->creditAmount(),
            'payment_mode'     => 'EXCHANGE',
            'description'      => "Kept in customer's wallet for next purchase: {$this->model_name} from " . ($this->customer->name ?? 'Customer'),
            'transaction_date' => $this->purchase_date,
            'shop_id'          => $this->shop_id,
        ];
    }

    /** Polymorphic-style link used by Transaction (entity_type/entity_id), not a real Eloquent polymorphic relation. */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'entity_id')->where('entity_type', self::class);
    }
}
