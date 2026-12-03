<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SupplierRefundResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'supplier_id'     => $this->supplier_id,
            'amount'          => $this->amount,
            'method'          => $this->method,
            'notes'           => $this->notes,
            'created_by'      => $this->created_by,
            'created_at'      => $this->created_at?->toIso8601ZuluString('microsecond'),
            'reversed_at'     => $this->reversed_at?->toIso8601ZuluString('microsecond'),
            'reversed_by'     => $this->reversed_by,
            'reversal_reason' => $this->reversal_reason,
        ];
    }
}
