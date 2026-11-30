<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerReturnResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $showsCost = $request->user()?->can('view-cost-data') ?? false;

        return [
            'id'            => $this->id,
            'return_number' => $this->return_number,
            'return_date'   => $this->return_date?->toDateString(),
            'status'        => $this->status,
            'store_id'      => $this->store_id,
            'order'         => $this->whenLoaded('order', fn () => [
                'id'             => $this->order->id,
                'invoice_number' => $this->order->invoice_number,
                'order_date'     => $this->order->order_date,
            ]),
            'customer'      => $this->whenLoaded('customer', fn () => [
                'id'         => $this->customer->id,
                'name'       => $this->customer->name,
                'phone'      => $this->customer->phone,
                'is_walk_in' => (bool) $this->customer->is_walk_in,
            ]),
            'store'         => $this->whenLoaded('store', fn () => ['id' => $this->store->id, 'name' => $this->store->name]),
            'total_value'   => $this->total_value,
            'offset_amount' => $this->offset_amount,
            'cash_amount'   => $this->cash_amount,
            'credit_amount' => $this->credit_amount,
            'offsets'       => $this->whenLoaded('payments', fn () => $this->payments
                ->where('method', 'return_offset')
                ->map(fn ($p) => ['invoice_number' => $p->order?->invoice_number, 'amount' => $p->amount])
                ->values()),
            'notes'         => $this->notes,
            'creator'       => $this->creator ? ['id' => $this->creator->id, 'name' => $this->creator->name] : null,
            'items'         => $this->items->map(fn ($item) => [
                'id'                => $item->id,
                'order_item_id'     => $item->order_item_id,
                'product_id'        => $item->product_id,
                'product_name'      => $item->orderItem?->product_name ?? __('messages.deleted_product'),
                'quantity'          => $item->quantity,
                'unit_name'         => $item->orderItem?->unit_name,
                'conversion_factor' => $item->conversion_factor,
                'base_quantity'     => $item->base_quantity,
                'line_value'        => $item->line_value,
                'unit_cost'         => $showsCost ? $item->unit_cost : null,
            ])->values(),
            'created_at'    => $this->created_at?->toIso8601ZuluString('microsecond'),
        ];
    }
}
