<?php

namespace App\Policies;

use App\Models\SupplierSheet;
use App\Models\User;

class SupplierSheetPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isTenantAdmin();
    }

    public function view(User $user, SupplierSheet $sheet): bool
    {
        return $user->tenant_id === $sheet->tenant_id && $user->isTenantAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isTenantAdmin();
    }
}
