<?php

namespace App\Rules;

use App\Models\User;
use App\Services\OpeningBalanceService;
use App\Support\LocalDateRange;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The day a payment is recorded for: never in the future; a past day only for
 * tenant_admin / store_manager, and not before the shop's start date.
 */
class PaymentDate implements ValidationRule
{
    public function __construct(private User $user) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $today = LocalDateRange::today(LocalDateRange::businessTimezone())->toDateString();

        if ($value > $today) {
            $fail(__('messages.payment_date_future'));
            return;
        }

        if ($value === $today) {
            return;
        }

        if ($this->user->role === 'store_staff') {
            $fail(__('messages.payment_date_today_only'));
            return;
        }

        $start = app(OpeningBalanceService::class)->startDate($this->user->tenant_id);
        if ($value < $start) {
            $fail(__('messages.payment_date_before_start', ['date' => $start]));
        }
    }
}
