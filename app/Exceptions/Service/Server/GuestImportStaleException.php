<?php

namespace App\Exceptions\Service\Server;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** The guest's config changed between the preview and the import. */
class GuestImportStaleException extends ConflictHttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(__('The guest changed since it was read. Review it again.'));
    }

    public function errorCode(): string
    {
        return 'import_stale';
    }
}
