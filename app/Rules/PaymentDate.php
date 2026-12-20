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

    /**
     * @return array{can_pick_past: bool, earliest: ?string}
     */
    public static function limitsFor(User $user): array
    {
        $canPickPast = $user->role !== 'store_staff';

        return [
            'can_pick_past' => $canPickPast,
            'earliest'      => $canPickPast ? app(OpeningBalanceService::class)->startDate($user->tenant_id) : null,
        ];
    }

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

        $limits = self::limitsFor($this->user);

        if (! $limits['can_pick_past']) {
            $fail(__('messages.payment_date_today_only'));
            return;
        }

        if ($value < $limits['earliest']) {
            $fail(__('messages.payment_date_before_start', ['date' => $limits['earliest']]));
        }
    }
}
