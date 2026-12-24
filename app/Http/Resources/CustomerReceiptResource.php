<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerReceiptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                  => $this->id,
            'customer_id'         => $this->customer_id,
            'amount'              => $this->amount,
            'credit_amount'       => $this->credit_amount,
            'method'              => $this->method,
            'payment_reference'   => $this->payment_reference,
            'paid_at'             => $this->paid_at,
            'source'              => $this->source,
            'replaces_receipt_id' => $this->replaces_receipt_id,
            'payments'            => $this->whenLoaded('payments', fn () => $this->payments->map(fn ($payment) => [
                'id'             => $payment->id,
                'order_id'       => $payment->order_id,
                'invoice_number' => $payment->order?->invoice_number,
                'amount'         => number_format((float) $payment->amount, 2, '.', ''),
            ])->all()),
        ];
    }
}
