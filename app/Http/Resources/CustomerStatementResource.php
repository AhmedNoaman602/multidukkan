<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerStatementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $money = fn ($amount) => $amount === null ? null : number_format((float) $amount, 2, '.', '');

        return [
            'customer' => [
                'id'   => $this->resource['customer']->id,
                'code'  => $this->resource['customer']->code,
                'name'  => $this->resource['customer']->name,
                'phone' => $this->resource['customer']->phone,
            ],
            'from'    => $this->resource['from'],
            'to'      => $this->resource['to'],
            'opening' => $money($this->resource['opening']),
            'rows'    => array_map(fn (array $row) => [
                'date'     => $row['date'],
                'kind'     => $row['kind'],
                'document' => $row['document'],
                'method'   => $row['method'],
                'debit'    => $money($row['debit']),
                'credit'   => $money($row['credit']),
                'balance'  => $money($row['balance']),
                'amount'   => $money($row['amount']),
            ], $this->resource['rows']),
            'totals'  => array_map($money, $this->resource['totals']),
            'summary' => array_map($money, $this->resource['summary']),
            'closing' => $money($this->resource['closing']),
        ];
    }
}
