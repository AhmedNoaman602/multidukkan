<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use App\Rules\BelongsToTenant;
use App\Models\Warehouse;
use App\Models\Supplier;
use App\Http\Requests\Concerns\UppercasesCodes;

class StoreProductRequest extends FormRequest
{
    use UppercasesCodes;

    protected function prepareForValidation(): void
    {
        $this->uppercase(['sku']);
    }

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $tenantId = Auth::user()->tenant_id;
        return [
            'name'      => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'sku' => [
                 'required',
                 'string',
                 Rule::unique('products', 'sku')
                     ->where('tenant_id', auth()->user()->tenant_id)
                     ->ignore($this->route('product')),
            ],
            'supplier_ids'   => ['sometimes', 'array'],
            'supplier_ids.*' => ['integer', new BelongsToTenant(Supplier::class, $tenantId)],
            'price'     => 'required|numeric|min:0|max:99999999.9999|decimal:0,4',
            'price_a'     => 'nullable|numeric|min:0|max:99999999.9999|decimal:0,4',
            'price_b'     => 'nullable|numeric|min:0|max:99999999.9999|decimal:0,4',
            'price_c'     => 'nullable|numeric|min:0|max:99999999.9999|decimal:0,4',
            'price_d'     => 'nullable|numeric|min:0|max:99999999.9999|decimal:0,4',
            'price_e'     => 'nullable|numeric|min:0|max:99999999.9999|decimal:0,4',
            'cost_price' => 'required|numeric|min:0|max:99999999.9999|decimal:0,4',
            // Initial stock is entered per location through stocks[].
            'opening_quantity' => 'prohibited',
            'unit'      => 'nullable|string|max:20',
            'secondary_unit'    => 'nullable|string|max:50',
            'conversion_factor' => 'nullable|integer|min:2',
            'stocks'                  => 'nullable|array',
            'stocks.*.warehouse_id' => [
            'required',
            'integer',
            'distinct',
             new BelongsToTenant(Warehouse::class, $tenantId),
        ],            'stocks.*.quantity'       => 'nullable|integer|min:0',
                      'stocks.*.unit_type'      => 'nullable|in:base,secondary',
                      // "2 box + 7 pcs": loose base units on top of a secondary-unit quantity. Input only.
                      'stocks.*.loose_quantity' => 'nullable|integer|min:0|prohibited_unless:stocks.*.unit_type,secondary',
                      'stocks.*.threshold'      => 'nullable|integer|min:0',
        ];
    }

    public function messages(): array
    {
        return ['cost_price.required' => __('messages.cost_price_required')];
    }
}
