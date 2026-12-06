<?php

namespace App\Services\Anchor;

use App\Models\Node;
use App\Models\Relay;

/**
 * Finds whichever record owns a bearer credential.
 *
 * An agent lives on a node and a relay has its own row, so the lookup asks
 * both. The uuid is unique within each table and is generated per
 * installation, so a collision across them is not a case worth handling; the
 * first hit is the answer.
 */
class AnchorIdentityService
{
    /** @return Node|Relay|null */
    public function resolve(?string $bearer): mixed
    {
        [$uuid, $secret] = array_pad(explode('.', $bearer ?? '', 2), 2, null);

        if ($uuid === null || $secret === null) {
            return null;
        }

        $installation = Node::query()->where('agent_uuid', $uuid)->first()
            ?? Relay::query()->where('uuid', $uuid)->first();

        if ($installation === null) {
            return null;
        }

        $known = $installation->anchorSecret();

        // hash_equals over a plain comparison for the usual reason, and a null
        // guard because a node row can exist with no agent at all.
        return $known !== null && hash_equals($known, $secret) ? $installation : null;
    }
}
