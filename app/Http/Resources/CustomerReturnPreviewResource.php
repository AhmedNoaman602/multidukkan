<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerReturnPreviewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $money = fn ($amount) => number_format((float) $amount, 2, '.', '');

        return [
            'total_value'         => $money($this->resource['total_value']),
            'lines'               => array_map(fn ($line) => [
                'order_item_id' => $line['order_item_id'],
                'quantity'      => $line['quantity'],
                'value'         => $money($line['value']),
            ], $this->resource['lines']),
            'offsets'             => array_map(fn ($offset) => [
                'order_id'       => $offset['order_id'],
                'invoice_number' => $offset['invoice_number'],
                'amount'         => $money($offset['amount']),
            ], $this->resource['offsets']),
            'offset_amount'       => $money($this->resource['offset_amount']),
            'leftover'            => $money($this->resource['leftover']),
            'settlement_required' => $this->resource['settlement_required'],
            'settlements'         => $this->resource['settlements'],
            'cash_allowed'        => $this->resource['cash_allowed'],
        ];
    }
}
