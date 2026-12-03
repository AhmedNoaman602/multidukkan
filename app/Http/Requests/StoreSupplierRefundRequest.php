<?php

namespace App\Http\Requests;

use App\Models\SupplierRefund;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSupplierRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999.99', 'decimal:0,2'],
            'method' => ['required', Rule::in(SupplierRefund::METHODS)],
            'notes'  => ['nullable', 'string', 'max:500'],
        ];
    }
}
