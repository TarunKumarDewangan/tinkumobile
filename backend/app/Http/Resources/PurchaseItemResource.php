<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PurchaseItemResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'product' => new ProductResource($this->whenLoaded('product')),
            'imei' => $this->imei,
            'ram' => $this->ram,
            'storage' => $this->storage,
            'color' => $this->color,
            'quantity' => $this->quantity,
            'received_quantity' => $this->received_quantity,
            'damaged_quantity' => $this->damaged_quantity,
            // units sent back to the supplier (set by the purchase list / bill view)
            'returned_quantity' => (int) ($this->resource->getAttribute('returned_quantity') ?? 0),
            'returned_imeis' => $this->resource->getAttribute('returned_imeis') ?? [],
            'unit_price' => $this->unit_price,
            // rate + its share of the bill's GST (set where the bill is shown)
            'cost_incl_gst' => $this->resource->getAttribute('cost_incl_gst'),
            'selling_price' => $this->selling_price,
            'wholeseller_price' => $this->wholeseller_price,
            'min_selling_price' => $this->min_selling_price,
            'max_selling_price' => $this->max_selling_price,
            'incentive_amount' => $this->incentive_amount,
            'total' => $this->total,
            'trade_disc_pct' => $this->trade_disc_pct,
            'cash_disc_pct' => $this->cash_disc_pct,
            'calc_gst_rate' => $this->calc_gst_rate,
            'apply_gst' => $this->apply_gst,
            'rate_ex_gst' => $this->rate_ex_gst,
            'rate_incl_gst' => $this->rate_incl_gst,
            'is_manual_rate' => $this->is_manual_rate,
        ];
    }
}
