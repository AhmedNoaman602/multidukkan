<?php

namespace App\Http\Resources;

use App\Models\CustomerReturn;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the returns list: an invoice with every listed return taken from it.
 * Expects ['order' => Order, 'returns' => Collection<CustomerReturn>].
 */
class InvoiceReturnsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $order   = $this->resource['order'];
        $returns = $this->resource['returns'];
        $active  = $returns->where('status', CustomerReturn::STATUS_POSTED);
        $sum     = fn (string $column) => number_format($active->sum(fn ($ret) => (int) round($ret->{$column} * 100)) / 100, 2, '.', '');

        return [
            'order'    => $order ? ['id' => $order->id, 'invoice_number' => $order->invoice_number] : null,
            'customer' => $order?->customer ? ['id' => $order->customer->id, 'name' => $order->customer->name] : null,
            'returns'  => CustomerReturnResource::collection($returns)->resolve($request),
            'amounts'  => [
                'total_value'   => $sum('total_value'),
                'offset_amount' => $sum('offset_amount'),
                'cash_amount'   => $sum('cash_amount'),
                'credit_amount' => $sum('credit_amount'),
            ],
        ];
    }
}
