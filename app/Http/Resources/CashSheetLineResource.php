<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CashSheetLineResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'position'      => $this->position,
            'customer'      => ['id' => $this->customer->id, 'name' => $this->customer->name],
            'amount'        => $this->amount,
            'credit_amount' => $this->credit_amount,
            'method'        => $this->method,
            'invoices'      => $this->whenLoaded('payments', fn () => $this->payments->map(fn ($payment) => [
                'payment_id'        => $payment->id,
                'order_id'          => $payment->order_id,
                'invoice_number'    => $payment->order?->invoice_number,
                'invoice_cancelled' => (bool) $payment->order?->trashed(),
                'amount'            => number_format((float) $payment->amount, 2, '.', ''),
                'refunded_amount'   => number_format((float) ($payment->refunded_amount ?? 0), 2, '.', ''),
            ])->all()),
            'receipt'       => new CustomerReceiptResource($this->whenLoaded('receipt')),
        ];
    }
}
