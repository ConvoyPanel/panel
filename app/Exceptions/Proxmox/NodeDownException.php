<?php

namespace App\Exceptions\Proxmox;

use App\Enums\Node\ConnectionErrorCode;
use App\Models\Node;
use App\Services\Nodes\NodeReachability;
use Illuminate\Http\Client\ConnectionException;

/**
 * The node isn't answering, so the call wasn't made.
 *
 * Thrown instead of the connection error the call would have waited for, by
 * {@see NodeReachability}. A connection failure as far as callers are
 * concerned: whatever handles an unreachable node handles this. The message is
 * for logs and carries the error that marked the node down.
 */
class NodeDownException extends ConnectionException
{
    public function __construct(
        public readonly Node $node,
        public readonly ConnectionErrorCode $connectionError,
        string $reason,
    ) {
        parent::__construct("{$node->name} isn't answering: {$reason}");
    }
}
