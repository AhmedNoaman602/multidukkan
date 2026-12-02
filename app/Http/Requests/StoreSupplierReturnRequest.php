<?php

namespace App\Http\Requests;

use App\Models\Warehouse;
use App\Rules\BelongsToTenant;
use Illuminate\Foundation\Http\FormRequest;

class StoreSupplierReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items'                          => ['required', 'array', 'min:1'],
            'items.*.purchase_order_item_id' => ['required', 'integer'],
            'items.*.quantity'               => ['required', 'integer', 'min:1'],
            'items.*.warehouse_id'           => ['nullable', 'integer', new BelongsToTenant(Warehouse::class, $this->user()->tenant_id)],
            'items.*.amount'                 => ['nullable', 'numeric', 'min:0.01', 'max:99999999.99', 'decimal:0,2'],
            'settlement'                     => ['nullable', 'in:credit,cash'],
            'notes'                          => ['nullable', 'string', 'max:500'],
        ];
    }
}
