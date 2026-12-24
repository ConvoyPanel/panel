<?php

namespace App\Http\Requests\Admin\Users;

use App\Auth\IdentityConfirmation;
use App\Exceptions\Http\RefusedException;
use App\Models\AdminRole;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Support\Facades\Gate;

/**
 * Reads the admin role out of a user payload, in either spelling.
 *
 * `admin_role_id` is what the panel sends. `is_root_admin` is the Application API's yes-or-no
 * spelling for billing extensions and provisioning scripts: true means the Superadmin role.
 *
 * `admin_role_id` wins when both are present, so a caller that has moved on is never second-guessed.
 */
trait ResolvesAdminRole
{
    public function resolvedAdminRoleId(?User $existing = null): ?int
    {
        if ($this->has('admin_role_id')) {
            $id = $this->input('admin_role_id');

            return $id === null || $id === '' ? null : (int) $id;
        }

        if ($this->has('is_root_admin')) {
            return $this->boolean('is_root_admin') ? AdminRole::superadmin()->id : null;
        }

        return $existing?->admin_role_id;
    }

    /**
     * Refuse to hand out a role the caller couldn't hold itself, then refuse to hand out any role
     * on a live cookie alone.
     *
     * The first is {@see UserPolicy::assignRole()}: a narrower admin assigns only a role whose
     * permissions it holds, and never the Superadmin role. A token without full access is held
     * to its abilities the same way.
     *
     * The second is because every role opens the admin area, so giving one out, or swapping one
     * for another, gets the same gate as minting a token or rebuilding a server. Taking a role
     * away only narrows an account and stays ungated. An API token clears it; see
     * IdentityConfirmation::satisfiedBy().
     */
    public function authorizeRoleGrant(?int $roleId, ?User $existing = null): void
    {
        if ($roleId === null || $roleId === $existing?->admin_role_id) {
            return;
        }

        $role = AdminRole::query()->findOrFail($roleId);

        Gate::forUser($this->user())->authorize('assignRole', [User::class, $role]);

        if (! IdentityConfirmation::satisfiedBy($this)) {
            throw RefusedException::forbidden('identity_confirmation_required', __('Your identity must be confirmed to assign an admin role.'));
        }
    }
}
