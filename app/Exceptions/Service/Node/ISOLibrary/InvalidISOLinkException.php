<?php

namespace App\Exceptions\Service\Node\ISOLibrary;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class InvalidISOLinkException extends UnprocessableEntityHttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(__('The ISO link provided is either unreachable or invalid.'));
    }

    public function errorCode(): string
    {
        return 'invalid_iso_link';
    }
}
