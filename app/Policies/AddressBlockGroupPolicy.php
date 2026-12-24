<?php

namespace App\Policies;

use App\Enums\Admin\AdminPermission;
use App\Models\AddressBlockGroup;
use App\Models\SystemActor;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

class AddressBlockGroupPolicy
{
    use HandlesAuthorization;

    /**
     * Determine whether the user can delete the model.
     */
    public function attachNode(User|SystemActor $user, AddressBlockGroup $addressBlockGroup): bool
    {
        return $user instanceof SystemActor || $user->hasAdminPermission(AdminPermission::ADDRESS_BLOCK_GROUPS_MANAGE);
    }

    /** Allowed while servers use the pool there: they keep their addresses, and only new ones stop. */
    public function detachNode(User|SystemActor $user, AddressBlockGroup $addressBlockGroup): Response
    {
        return $user instanceof SystemActor || $user->hasAdminPermission(AdminPermission::ADDRESS_BLOCK_GROUPS_MANAGE)
            ? $this->allow()
            : $this->deny(__('Your role cannot change address pools.'));
    }

    public function delete(User|SystemActor $user, AddressBlockGroup $addressBlockGroup): Response
    {
        $isInUse = $addressBlockGroup->addressBlocks()
            ->whereHas('addresses', function ($query) {
                $query->whereNotNull('server_id');
            })
            ->exists();

        if ($isInUse) {
            return $this->deny(__("This pool can't be deleted while servers use its addresses."));
        }

        return $this->allow();
    }
}
