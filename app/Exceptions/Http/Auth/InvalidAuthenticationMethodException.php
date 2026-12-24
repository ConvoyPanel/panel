<?php

namespace App\Exceptions\Http\Auth;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class InvalidAuthenticationMethodException extends UnprocessableEntityHttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(__('No valid authentication method provided.'));
    }

    public function errorCode(): string
    {
        return 'invalid_authentication_method';
    }
}
