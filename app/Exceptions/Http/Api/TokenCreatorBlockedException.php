<?php

namespace App\Exceptions\Http\Api;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class TokenCreatorBlockedException extends AccessDeniedHttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(__('The admin who created this token is suspended or can no longer manage API tokens. Create a new token from another account.'));
    }

    public function errorCode(): string
    {
        return 'token_creator_blocked';
    }
}
