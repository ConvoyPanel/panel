<?php

namespace App\Exceptions\Http\Server;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ConfigModifiedException extends ConflictHttpException implements HasErrorCode
{
    /**
     * Thrown when Proxmox rejects a config update because the digest no longer
     * matches — i.e. the configuration changed between our read and write.
     *
     * Intentionally carries only a generic message and no previous exception so
     * the raw Proxmox response (which may reference node internals) never
     * reaches the client.
     */
    public function __construct()
    {
        parent::__construct(
            __("The server's configuration changed while this was saving. Try again."),
        );
    }

    public function errorCode(): string
    {
        return 'config_modified';
    }
}
