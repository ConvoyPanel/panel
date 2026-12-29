<?php

namespace App\Http\Controllers\Admin\Nodes;

use App\Data\Node\MissingGuestData;
use App\Data\Node\NodeGuestsData;
use App\Enums\Server\ServerFlagReason;
use App\Models\Node;
use App\Models\Server;
use App\Models\UnmanagedGuest;

class NodeGuestController
{
    /** What the last polls found, so it answers for a node that is down too. */
    public function __invoke(Node $node): NodeGuestsData
    {
        return new NodeGuestsData(
            missing: $node->servers()
                ->where('flag_reason', ServerFlagReason::GUEST_MISSING)
                ->orderBy('vmid')
                ->get()
                ->map(fn (Server $server): MissingGuestData => new MissingGuestData($server->id, $server->name, $server->vmid))
                ->values()
                ->all(),
            unmanagedCount: UnmanagedGuest::query()->where('node_id', $node->id)->count(),
        );
    }
}
