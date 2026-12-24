<?php

namespace App\Http\Requests\Admin;

use App\Exceptions\Http\RefusedException;
use App\Models\PersonalAccessToken;
use App\Models\SystemActor;

/** Creating, changing and deleting roles is for a full administrator, or a token with full access. */
trait AuthorsAdminRoles
{
    protected function ensureCanAuthorRoles(): void
    {
        $actor = $this->actor();

        if (! $actor instanceof SystemActor && ! $actor->is_root_admin) {
            throw RefusedException::forbidden('full_admin_required', __('Only a full administrator can author roles.'));
        }

        $token = $actor->currentAccessToken();

        if ($token instanceof PersonalAccessToken && ! in_array('*', $token->abilities ?? [], true)) {
            throw RefusedException::forbidden('full_access_token_required', __('Only a token with full access can author roles.'));
        }
    }
}
