<?php

namespace App\Http\Resources;

use App\Models\CustomerReturn;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
/**
 * API Resource for formatting Order data with payment status resolution.
 * 
 * This resource transforms the Order model into a JSON-friendly array,
 * including calculated totals and a resolved status (paid/unpaid) based
 * on the customer's current ledger balance.
 * 
 * Connections:
 * - Uses {@see \App\Services\LedgerService} to check customer balances.
 */
class OrderResource extends JsonResource
{
    /**
     * Disable JSON wrapping for this resource.
     *
     * @var string|null
     */
    public static $wrap = null;

    /**

     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
   public function toArray(Request $request): array
{
    $subtotal  = $this->items->sum(fn($i) => $i->unit_price * $i->quantity);
    $discount  = (float) ($this->discount ?? 0);
    // orders.total is the authoritative charge amount (ADR-004) — may differ from
    // subtotal - discount when a manual_total override was applied at creation.
    $total     = (float) $this->total;
    $totalPaid = $this->settledAmount();
    $displayPaid = min($totalPaid, $total);
    $showsCost = $request->user()?->can('view-cost-data') ?? false;

    return [
        'id'         => $this->id,
        'invoice_number' => $this->invoice_number,
        'kind'       => $this->kind,
        'tenant_id'  => $this->tenant_id,
        'store_id'   => $this->store_id,
        'customer_id'=> $this->customer_id,
        'customer_name' => $this->customer_name_snapshot ?? $this->customer?->name ?? __('messages.deleted_customer'),
        'created_by' => $this->created_by,
        'notes'      => $this->notes,
        'subtotal'       => Money::total($subtotal),
        'discount'       => $discount,
        'manual_total'   => $this->manual_total !== null ? (float) $this->manual_total : null,
        'total'      => $total,
        'paid' => $displayPaid,
        'customer_phone' => $this->customer?->phone ?? '',
        'customer_price_tier' => $this->customer?->price_tier ?? 'default',
        'payments_count' => $this->payments->count(),
        'payments' => $this->payments
                ->filter(fn($p) => $p->counts_as_cash)
                ->map(fn($p) => [
                    'id'              => $p->id,
                    'order_id'        => $p->order_id,
                    'amount'          => $p->amount,
                    'refunded_amount' => $p->refunded_amount ?? 0,
                    'method'          => $p->method,
                ])
                ->values(),
        'refundable_amount' => $this->payments
                        ->filter(fn($p) => $p->counts_as_cash)
                        ->sum(fn($p) => $p->amount - ($p->refunded_amount ?? 0)), 

        'store_name'     => $this->store?->name ?? '',
        'status'     => $this->resolveStatus($totalPaid, $total),
        'items_count' => $this->items->sum(fn($item) => $item->baseQuantity()),
        'items'      => $this->items->map(fn($item) => [
            'id' => $item->id,
            'product_id' => $item->product_id,
            'product_name' => $item->product_name,
            'warehouse_name' => $item->warehouse?->name ?? '—',
            'quantity'     => $item->quantity,
            'unit_price'   => $item->unit_price,
            'unit_type'    => $item->unit_type,
            'unit_label'   => $item->unit_name,
            'conversion_factor' => $item->conversion_factor,
            'base_quantity' => $item->baseQuantity(),
            'total'        => $item->unit_price * $item->quantity,
            ...($showsCost ? ['cost_price' => $item->unit_cost_at_sale === null ? null : (float) $item->unit_cost_at_sale] : []),
            ...($this->relationLoaded('customerReturns') ? ['returned_quantity' => $this->returnedQuantity($item->id)] : []),
        ]),
        'amount_remaining' => max(0, round($total - $totalPaid , 2)),
        ...($showsCost && ! $this->isOpening() ? $this->profitFields($total) : []),
        'created_at' => $this->created_at?->toIso8601ZuluString('microsecond'),
        'order_date' => $this->order_date,
        'has_active_return' => $hasActiveReturn = $this->hasActiveReturn(),
        'date_editable' => $this->createdToday() && ! $hasActiveReturn,
        'returns' => CustomerReturnResource::collection($this->whenLoaded('customerReturns')),
    ];
}

private function activeReturns()
{
    return $this->customerReturns->where('status', CustomerReturn::STATUS_POSTED);
}

private function returnedQuantity(int $orderItemId): int
{
    return (int) $this->activeReturns()->flatMap->items->where('order_item_id', $orderItemId)->sum('quantity');
}

// The list loads has_active_return with withExists, the detail page loads the returns,
// and a single invoice (create, update) asks once.
private function hasActiveReturn(): bool
{
    if ($this->relationLoaded('customerReturns')) {
        return $this->activeReturns()->isNotEmpty();
    }

    if (array_key_exists('has_active_return', $this->resource->getAttributes())) {
        return (bool) $this->resource->getAttribute('has_active_return');
    }

    return $this->customerReturns()->where('status', CustomerReturn::STATUS_POSTED)->exists();
}
private function profitFields(float $total): array
{
    $cost = $this->costOfGoods();

    return [
        'cost'               => $cost === null ? null : round($cost, 2),
        'gross_profit'       => $cost === null ? null : round($total - $cost, 2),
        'unknown_cost_lines' => $this->unknownCostLines(),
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
