<?php

namespace App\Http\Requests;

use App\Models\Supplier;
use App\Models\SupplierSheet;
use App\Rules\BelongsToTenant;
use App\Rules\PaymentDate;
use Illuminate\Foundation\Http\FormRequest;

class SupplierSheetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', SupplierSheet::class);
    }

    protected function prepareForValidation(): void
    {
        $key = $this->header('Idempotency-Key');
        $this->merge(['idempotency_key' => $key === '' ? null : $key]);
    }

    public function rules(): array
    {
        $user = $this->user();

        return [
            'sheet_date'          => ['bail', 'nullable', 'date_format:Y-m-d', new PaymentDate($user)],
            'lines'               => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.supplier_id' => ['required', 'integer', new BelongsToTenant(Supplier::class, $user->tenant_id)],
            'lines.*.amount'      => ['required', 'numeric', 'min:0.01', 'max:99999999.99', 'decimal:0,2'],
            'lines.*.method'      => ['required', 'in:cash,bank_transfer,instapay,vodafone_cash,orange_cash,check'],
            'idempotency_key'     => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_-]+$/'],
        ];
    }
}
