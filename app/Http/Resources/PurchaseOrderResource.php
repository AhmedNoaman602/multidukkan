<?php

namespace App\Http\Resources;

use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
class PurchaseOrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
       public function toArray(Request $request): array
{
    $subtotal  = $this->items->sum(fn($i) => $i->unit_price * $i->quantity);
    // purchase_orders.total is the authoritative charge amount, mirroring ADR-004 for orders.
    $total     = (float) $this->total;
    $totalPaid = $this->supplierPayments->sum('amount');
    $returned  = $this->supplierPayments->where('method', 'return_offset')->sum('amount');

    return [
        'id'             => $this->id,
        'invoice_number' => $this->invoice_number,
        'kind'           => $this->kind,
        'tenant_id'      => $this->tenant_id,
        'supplier_id'    => $this->supplier_id,
        'supplier_name'  => $this->supplier_name_snapshot ?? $this->supplier?->name ?? __('messages.deleted_supplier'),
        'supplier_phone' => $this->supplier->phone ?? '',
        'notes'          => $this->notes,
        'order_date'     => $this->order_date,
        'subtotal'       => Money::total($subtotal),
        'total'          => $total,
        'status'         => $this->resolveStatus($totalPaid, $total),
        'items_count'    => $this->items->count(),
        'items'          => $this->items->map(fn($item) => [
            'id'           => $item->id,
            'product_id'   => $item->product_id,
            'product_name' => $item->product?->name ?? __('messages.deleted_product'),
            'warehouse_name' => $item->warehouse?->name,
            'quantity'     => $item->quantity,
            'unit_type'    => $item->unit_type,
            'unit_label'   => $item->unit_name,
            'conversion_factor' => $item->conversion_factor,
            'base_quantity' => $item->baseQuantity(),
            'unit_price'   => $item->unit_price,
            'total'        => $item->unit_price * $item->quantity,
            ...($item->hasAttribute('returned_quantity')
                ? ['returned_quantity' => (int) $item->returned_quantity]
                : []),
        ]),
        'amount_remaining' => max(0, round($total - $totalPaid , 2)),
        'returned_amount'  => round((float) $returned, 2),
        ...($this->hasAttribute('unpaid_after_correction')
            ? ['unpaid_after_correction' => $this->unpaid_after_correction]
            : []),
        'returns'          => $this->whenLoaded('supplierReturns', fn () => SupplierReturnResource::collection($this->supplierReturns)),
        'created_at' => $this->created_at?->toIso8601ZuluString('microsecond'),
    ];
}
private function resolveStatus(float $totalPaid, float $total): string
{
    if ($totalPaid >= $total) {
        return 'paid';
    }

    return 'unpaid';
}
}
