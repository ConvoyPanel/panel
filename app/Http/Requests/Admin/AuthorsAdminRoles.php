<?php

namespace App\Http\Requests\Admin;

use App\Models\PersonalAccessToken;
use App\Models\SystemActor;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Creating, changing and deleting roles is for a full administrator, or a token with full access. */
trait AuthorsAdminRoles
{
    protected function ensureCanAuthorRoles(): void
    {
        $actor = $this->actor();

        if (! $actor instanceof SystemActor && ! $actor->is_root_admin) {
            throw new AccessDeniedHttpException(__('Only a full administrator can author roles.'));
        }

        $token = $actor->currentAccessToken();

        if ($token instanceof PersonalAccessToken && ! in_array('*', $token->abilities ?? [], true)) {
            throw new AccessDeniedHttpException(__('Only a token with full access can author roles.'));
        }
    }
}
