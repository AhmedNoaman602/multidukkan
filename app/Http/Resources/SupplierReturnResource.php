<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SupplierReturnResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'return_number'     => $this->return_number,
            'return_date'       => $this->return_date?->toDateString(),
            'supplier_id'       => $this->supplier_id,
            'purchase_order_id' => $this->purchase_order_id,
            'invoice_number'    => $this->whenLoaded('purchaseOrder', fn () => $this->purchaseOrder?->invoice_number),
            'supplier'          => $this->whenLoaded('supplier', fn () => $this->supplier
                ? ['id' => $this->supplier->id, 'name' => $this->supplier->name, 'phone' => $this->supplier->phone]
                : null),
            'total_value'       => $this->total_value,
            'offset_amount'     => $this->offset_amount,
            'cash_amount'       => $this->cash_amount,
            'credit_amount'     => $this->credit_amount,
            'offsets'           => $this->whenLoaded('offsets', fn () => $this->offsets->map(fn ($offset) => [
                'purchase_order_id' => $offset->purchase_order_id,
                'invoice_number'    => $offset->purchaseOrder?->invoice_number,
                'amount'            => $offset->amount,
            ])->values()),
            'status'            => $this->status,
            'notes'             => $this->notes,
            'creator'           => $this->whenLoaded('creator', fn () => $this->creator
                ? ['id' => $this->creator->id, 'name' => $this->creator->name]
                : null),
            'items'             => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id'                     => $item->id,
                'purchase_order_item_id' => $item->purchase_order_item_id,
                'product_id'             => $item->product_id,
                'product_name'           => $item->product?->name ?? __('messages.deleted_product'),
                'unit_name'              => $item->relationLoaded('purchaseOrderItem') ? $item->purchaseOrderItem?->unit_name : null,
                'base_unit'              => $item->product?->unit,
                'warehouse_name'         => $item->relationLoaded('warehouse') ? $item->warehouse?->name : null,
                'quantity'               => $item->quantity,
                'base_quantity'          => $item->base_quantity,
                'line_amount'            => $item->line_amount,
                'unit_cost'              => $item->unit_cost,
                'cost_difference'        => round((float) $item->line_amount - $item->base_quantity * (float) $item->unit_cost, 2),
            ])),
            'created_at'        => $this->created_at?->toIso8601ZuluString('microsecond'),
        ];
    }
}
