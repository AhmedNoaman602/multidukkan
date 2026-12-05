<?php

namespace App\Http\Requests;

use App\Support\LocalDateRange;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CustomerStatementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('viewStatement', $this->route('customer'));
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

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($this->route('customer')?->is_walk_in) {
                    $validator->errors()->add('customer', __('messages.statement_walk_in'));
                }
            },
        ];
    }
}
