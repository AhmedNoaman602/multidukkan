<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;

class CustomerReturnPolicy
{
    /** Any role may take a return (rule 4), staff and managers only on their own store's invoices. */
    public function create(User $user, Order $order): bool
    {
        if ($user->tenant_id !== $order->tenant_id) {
            return false;
        }

        return $user->isTenantAdmin() || $user->store_id === $order->store_id;
    }
}
