<?php

namespace App\Exceptions\Service\Server;

use App\Enums\Server\ImportBlockReason;
use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The guest can't be imported at all. The message is the reason's key; the
 * frontend words it.
 */
class GuestImportRefusedException extends ConflictHttpException implements HasErrorCode
{
    public function __construct(public readonly ImportBlockReason $reason)
    {
        parent::__construct($reason->value);
    }

    public function errorCode(): string
    {
        return 'import_refused';
    }
}
