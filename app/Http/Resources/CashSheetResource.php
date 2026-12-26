<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CashSheetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'sheet_date' => $this->sheet_date->toDateString(),
            'total'      => $this->total,
            'store_id'   => $this->store_id,
            'user'       => $this->whenLoaded('user', fn () => ['id' => $this->user->id, 'name' => $this->user->name]),
            'created_at'  => $this->created_at,
            'lines_count' => $this->whenCounted('lines'),
            'lines'       => CashSheetLineResource::collection($this->whenLoaded('lines')),
        ];
    }
}
