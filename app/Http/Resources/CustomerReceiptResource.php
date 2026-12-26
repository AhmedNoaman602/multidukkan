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
            'invoices'            => $this->whenLoaded('payments', fn () => $this->payments->map(fn ($payment) => [
                'payment_id'        => $payment->id,
                'order_id'          => $payment->order_id,
                'invoice_number'    => $payment->order?->invoice_number,
                'invoice_cancelled' => (bool) $payment->order?->trashed(),
                'amount'            => number_format((float) $payment->amount, 2, '.', ''),
                'refunded_amount'   => number_format((float) ($payment->refunded_amount ?? 0), 2, '.', ''),
            ])->all()),
            'sheet'               => $this->whenLoaded('cashSheetLine', fn () => $this->sheet($request)),
            'edited'              => $this->whenLoaded('replaces', fn () => $this->edited()),
            'can_edit'            => $request->user()->can('update', $this->resource),
            'edit_blocked'        => $this->whenLoaded('payments', fn () => $this->editBlocked()),
        ];
    }

    private function sheet(Request $request): ?array
    {
        $sheet = $this->cashSheetLine?->cashSheet;

        return $sheet === null ? null : [
            'id'         => $sheet->id,
            'sheet_date' => $sheet->sheet_date->toDateString(),
            'can_view'   => $request->user()->can('view', $sheet),
        ];
    }

    /** The last change only; the older ones are on the activity page. */
    private function edited(): ?array
    {
        return $this->replaces === null ? null : [
            'amount'            => $this->replaces->amount,
            'method'            => $this->replaces->method,
            'payment_reference' => $this->replaces->payment_reference,
            'by'                => $this->user?->name,
            'at'                => $this->created_at,
        ];
    }
}
