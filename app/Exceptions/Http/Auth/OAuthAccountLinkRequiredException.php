<?php

namespace App\Exceptions\Http\Auth;

use App\Exceptions\HasErrorCode;
use App\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The identity's verified email belongs to an account it isn't linked to, and the provider's email
 * addresses aren't trusted. The account's owner has to sign in to link it.
 */
class OAuthAccountLinkRequiredException extends AccessDeniedHttpException implements HasErrorCode
{
    public function __construct(public readonly User $user)
    {
        parent::__construct(__('This email already has a Convoy account. Sign in to link it.'));
    }

    public function errorCode(): string
    {
        return 'oauth_link_required';
    }
}
