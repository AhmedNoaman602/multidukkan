<?php

namespace App\Policies;

use App\Models\CashSheet;
use App\Models\User;

class CashSheetPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, CashSheet $sheet): bool
    {
        if ($user->tenant_id !== $sheet->tenant_id) {
            return false;
        }

        return $user->isTenantAdmin() || ($user->store_id !== null && $user->store_id === $sheet->store_id);
    }
}
