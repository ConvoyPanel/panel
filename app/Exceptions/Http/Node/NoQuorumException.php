<?php

namespace App\Exceptions\Http\Node;

use App\Exceptions\HasErrorCode;
use App\Services\Nodes\NodeQuorumService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The node's cluster has no quorum, so Proxmox can stop a guest there and not start it again.
 * See {@see NodeQuorumService}.
 */
class NoQuorumException extends ConflictHttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(__("Proxmox can't start servers on this node right now. Try again later."));
    }

    public function errorCode(): string
    {
        return 'node_without_quorum';
    }
}
