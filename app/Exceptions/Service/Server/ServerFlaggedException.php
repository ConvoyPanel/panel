<?php

namespace App\Exceptions\Service\Server;

use App\Enums\Server\ServerFlagReason;
use App\Exceptions\HasErrorCode;
use App\Models\Server;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The server's placement is flagged for a human (see ServerPlacementService)
 * and the requested operation could act on stale or ambiguous coordinates.
 */
class ServerFlaggedException extends ConflictHttpException implements HasErrorCode
{
    public readonly ?ServerFlagReason $reason;

    public function __construct(Server $server)
    {
        $this->reason = $server->flag_reason;

        parent::__construct(__('Server :uuid_short is flagged (:flag_reason). Resolve the flag, then try again.', ['uuid_short' => $server->uuid_short, 'flag_reason' => $server->flag_reason->value ?? __('unknown')]));
    }

    public function errorCode(): string
    {
        return 'server_flagged';
    }
}
