<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SupplierSheetLineResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'       => $this->id,
            'position' => $this->position,
            'supplier' => ['id' => $this->receipt->supplier->id, 'name' => $this->receipt->supplier->name],
            'receipt'  => new SupplierReceiptResource($this->receipt),
        ];
    }
}
