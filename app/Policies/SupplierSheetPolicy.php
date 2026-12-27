<?php

namespace App\Policies;

use App\Models\User;

class SupplierSheetPolicy
{
    public function create(User $user): bool
    {
        return $user->isTenantAdmin();
    }
}
