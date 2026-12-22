<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use App\Models\Customer;
use App\Rules\BelongsToTenant;
use App\Rules\PaymentDate;

class AutoPaymentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $key = $this->header('Idempotency-Key');
        $this->merge(['idempotency_key' => $key === '' ? null : $key]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $tenantId = auth()->user()->tenant_id;

        return [
            'customer_id' => ['required', 'integer', new BelongsToTenant(Customer::class, $tenantId)],
            'amount'      => ['required', 'numeric', 'min:0.01', 'max:99999999.99', 'decimal:0,2'],
            'method'      => ['required', 'in:cash,bank_transfer,instapay,vodafone_cash,orange_cash,check'],
            'payment_reference' => ['nullable', 'string', 'max:255'],
            'paid_on'           => ['bail', 'nullable', 'date_format:Y-m-d', new PaymentDate(auth()->user())],
            'idempotency_key'   => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_-]+$/'],
        ];
    }
}
