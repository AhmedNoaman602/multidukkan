<?php

namespace App\Policies;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class CustomerPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Customer $customer): bool
    {
        return $user->tenant_id === $customer->tenant_id;
    }

    public function viewStatement(User $user, Customer $customer): bool
    {
        return $user->tenant_id === $customer->tenant_id
            && in_array($user->role, ['tenant_admin', 'store_manager'], true);
    }

    /**
     * Determine whether the user can create models.
     */
public function create(User $user): bool
{
    return in_array($user->role, ['tenant_admin', 'store_manager', 'store_staff']);
}


    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Customer $customer): bool
    {
        return $user->tenant_id === $customer->tenant_id && in_array($user->role, ['tenant_admin', 'store_manager','store_staff']);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Customer $customer): bool
    {
        return $user->tenant_id === $customer->tenant_id && $user->role === 'tenant_admin';
    } 

}
