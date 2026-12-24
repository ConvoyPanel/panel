<?php

namespace App\Exceptions\Http\Passkey;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Throwable;

class InvalidAuthenticatorAttestationResponse extends UnprocessableEntityHttpException implements HasErrorCode
{
    public function __construct(Throwable $exception)
    {
        parent::__construct(
            __('The given passkey could not be validated. Please check the format and try again.'),
            $exception,
        );
    }

    public function errorCode(): string
    {
        return 'invalid_authenticator_attestation_response';
    }
}
