<?php

namespace App\Policies;

use App\Models\SupplierReceipt;
use App\Models\User;

class SupplierReceiptPolicy
{
    /** Only the owner pays suppliers, so only the owner corrects those payments. */
    public function update(User $user, SupplierReceipt $receipt): bool
    {
        return $user->tenant_id === $receipt->tenant_id && $user->isTenantAdmin();
    }
}
