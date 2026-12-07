<?php

namespace App\Exceptions\Proxmox;

use App\Models\Node;
use Illuminate\Http\Client\ConnectionException;

/**
 * The panel has no way to call this node's Proxmox API.
 *
 * Every call goes through the node's agent, so a node without one, or with an
 * agent that holds no API token, cannot be managed at all. A connection
 * failure as far as callers are concerned: the node status poll and every
 * other place that already handles an unreachable node handle this the same
 * way, with this message.
 */
class AgentUnavailableException extends ConnectionException
{
    public static function for(Node $node): self
    {
        return new self(match (true) {
            ! $node->hasAnchor() => "Anchor isn't installed on {$node->name}. Install it there and run the enrollment command from the node's Settings page.",
            blank($node->anchorPublicUrl()) => "The panel has no address for Anchor on {$node->name}. Set the node's address in its settings.",
            default => "Anchor on {$node->name} can't carry Proxmox API calls. Update it there and run the enrollment command from the node's Settings page again.",
        });
    }
}
