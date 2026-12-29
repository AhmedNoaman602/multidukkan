<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SupplierStatementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $money = fn ($amount) => $amount === null ? null : number_format((float) $amount, 2, '.', '');

        return [
            'supplier' => [
                'id'    => $this->resource['supplier']->id,
                'code'  => $this->resource['supplier']->code,
                'name'  => $this->resource['supplier']->name,
                'phone' => $this->resource['supplier']->phone,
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
                'edited'   => $row['edited'],
            ], $this->resource['rows']),
            'totals'  => array_map($money, $this->resource['totals']),
            'summary' => array_map($money, $this->resource['summary']),
            'closing' => $money($this->resource['closing']),
        ];
    }
}
