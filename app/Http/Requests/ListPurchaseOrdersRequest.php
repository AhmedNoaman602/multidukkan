<?php

namespace App\Http\Requests;

use App\Models\Product;
use App\Rules\BelongsToTenant;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ListPurchaseOrdersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'search'     => ['nullable', 'string', 'max:100'],
            'product_id' => ['nullable', 'integer', new BelongsToTenant(Product::class, $this->user()->tenant_id)],
            'date_exact' => ['nullable', 'date_format:Y-m-d'],
            'date_from'  => ['nullable', 'date_format:Y-m-d'],
            'date_to'    => ['nullable', 'date_format:Y-m-d'],
            'year'       => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month'      => ['nullable', 'integer', 'min:1', 'max:12'],
            'page'       => ['nullable', 'integer', 'min:1'],
        ];
    }
}
