<?php

namespace App\Http\Requests\Admin\Users;

use App\Auth\IdentityConfirmation;
use App\Models\AdminRole;
use App\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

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
     * Refuse to grant an admin role on a live cookie alone.
     *
     * Every role opens the admin area, so giving one out, or swapping one for another, gets the
     * same gate as minting a token or rebuilding a server. Taking a role away only narrows an
     * account and stays ungated. An API token clears it; see IdentityConfirmation::satisfiedBy().
     */
    public function ensureIdentityConfirmedToGrant(?int $roleId, ?User $existing = null): void
    {
        if ($roleId === null || $roleId === $existing?->admin_role_id) {
            return;
        }

        if (! IdentityConfirmation::satisfiedBy($this)) {
            throw new AccessDeniedHttpException('Your identity must be confirmed to assign an admin role.');
        }
    }
}
