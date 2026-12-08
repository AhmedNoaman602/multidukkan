<?php

namespace App\Http\Requests;

use App\Support\LocalDateRange;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SupplierStatementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('view', $this->route('supplier'));
    }

    protected function prepareForValidation(): void
    {
        $today = LocalDateRange::today(LocalDateRange::businessTimezone());

        $this->merge([
            'from' => $this->filled('from') ? $this->input('from') : $today->copy()->startOfYear()->toDateString(),
            'to'   => $this->filled('to') ? $this->input('to') : $today->toDateString(),
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d'],
            'to'   => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }
}
