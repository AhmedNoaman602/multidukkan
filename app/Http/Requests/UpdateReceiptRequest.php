<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amount'            => ['required', 'numeric', 'min:0.01', 'max:99999999.99', 'decimal:0,2'],
            'method'            => ['required', 'in:cash,bank_transfer,instapay,vodafone_cash,orange_cash,check'],
            'payment_reference' => ['nullable', 'string', 'max:255'],
        ];
    }
}
