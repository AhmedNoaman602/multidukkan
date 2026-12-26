<?php

namespace App\Policies;

use App\Models\CustomerReceipt;
use App\Models\User;
use App\Support\LocalDateRange;

class CustomerReceiptPolicy
{
    /**
     * The owner corrects any payment. A manager corrects their store's, except what the owner
     * recorded or corrected. Staff correct only their own, on the day it was received.
     */
    public function update(User $user, CustomerReceipt $receipt): bool
    {
        if ($user->tenant_id !== $receipt->tenant_id) {
            return false;
        }

        if ($user->isTenantAdmin()) {
            return true;
        }

        if ($user->store_id === null || $user->store_id !== $receipt->store_id) {
            return false;
        }

        return match ($user->role) {
            'store_manager' => in_array($receipt->user->role, ['store_manager', 'store_staff'], true),
            'store_staff'   => $receipt->user_id === $user->id
                && $receipt->paid_at >= LocalDateRange::today(LocalDateRange::businessTimezone()),
            default         => false,
        };
    }
}
