<?php

namespace App\Policies;

use App\Models\CustomerReceipt;
use App\Models\User;

class CustomerReceiptPolicy
{
    public function update(User $user, CustomerReceipt $receipt): bool
    {
        return $user->tenant_id === $receipt->tenant_id && $user->isTenantAdmin();
    }
}
