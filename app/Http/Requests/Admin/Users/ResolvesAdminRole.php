<?php

namespace App\Http\Requests\Admin\Users;

use App\Models\AdminRole;
use App\Models\User;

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
}
