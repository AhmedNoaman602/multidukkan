<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreCustomerReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Shape only. Whether each line is on the invoice, how many are left to return and what they
     * are worth is decided by CustomerReturnService under its locks.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'items'                 => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity'      => ['required', 'integer', 'min:1', 'max:1000000'],
            'settlement'            => ['nullable', 'string', 'in:cash,credit'],
            'notes'                 => ['nullable', 'string', 'max:1000'],
        ];
    }
}
