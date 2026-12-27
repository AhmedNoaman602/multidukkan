<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

class SupplierReceiptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                  => $this->id,
            'supplier_id'         => $this->supplier_id,
            'amount'              => $this->amount,
            'credit_amount'       => $this->whenLoaded('payments', fn () => number_format(
                (float) $this->payments->whereNull('purchase_order_id')->sum('amount'), 2, '.', ''
            )),
            'reversed_amount'     => $this->whenLoaded('payments', fn () => number_format($this->reversedAmount(), 2, '.', '')),
            'method'              => $this->method,
            'paid_at'             => $this->paid_at,
            'source'              => $this->source,
            'replaces_receipt_id' => $this->replaces_receipt_id,
            'purchases'           => $this->whenLoaded('payments', fn () => $this->pieces()->whereNotNull('purchase_order_id')->map(fn ($payment) => [
                'payment_id'        => $payment->id,
                'purchase_order_id' => $payment->purchase_order_id,
                'invoice_number'    => $payment->purchaseOrder?->invoice_number,
                'amount'            => number_format((float) $payment->amount, 2, '.', ''),
                'cancelled'         => $payment->trashed(),
            ])->values()->all()),
            'credit'              => $this->whenLoaded('cancelledPayments', fn () => $this->credit()),
            'sheet'               => $this->whenLoaded('sheetLine', fn () => $this->sheet()),
            'edited'              =>$this->whenLoaded('replaces', fn () => $this->edited()),
            'can_edit'            => $request->user()->can('update', $this->resource),
            'edit_blocked'        => $this->whenLoaded('payments', fn () => $this->editBlocked()),
        ];
    }

    /** The payments in the order they were made, with the cancelled ones where they are loaded. */
    private function pieces(): Collection
    {
        return $this->relationLoaded('cancelledPayments')
            ? $this->payments->concat($this->cancelledPayments)->sortBy('id')
            : $this->payments;
    }

    private function credit(): ?array
    {
        $payment = $this->pieces()->whereNull('purchase_order_id')->first();

        return $payment === null ? null : [
            'payment_id' => $payment->id,
            'amount'     => number_format((float) $payment->amount, 2, '.', ''),
            'cancelled'  => $payment->trashed(),
        ];
    }

    private function sheet(): ?array
    {
        $sheet = $this->sheetLine?->sheet;

        return $sheet === null ? null : [
            'id'         => $sheet->id,
            'sheet_date' => $sheet->sheet_date->toDateString(),
        ];
    }

    /** The last change only; the older ones are on the activity page. */
    private function edited(): ?array
    {
        return $this->replaces === null ? null : [
            'amount' => $this->replaces->amount,
            'method' => $this->replaces->method,
            'by'     => $this->user?->name,
            'at'     => $this->created_at,
        ];
    }
}
