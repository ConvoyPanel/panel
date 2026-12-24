<?php

namespace App\Data\Admin\Overview;

use App\Enums\Anchor\PanelKeyStatus;
use App\Enums\Anchor\PanelTlsMode;
use App\Enums\Node\ConnectionErrorCode;
use App\Enums\Node\NodeStatus;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/** Per-node row of the overview: identity, server count, and memory allocation. */
class NodeSummaryData extends Data
{
    public function __construct(
        public int $id,
        public string $displayName,
        public string $name,
        public string $fqdn,
        public int $servers,
        public NodeStatus $status,
        /** Why it is unreachable. Null while it isn't. */
        public ?ConnectionErrorCode $statusCode,
        /** The last time it answered. */
        public ?CarbonInterface $lastSeenAt,
        public ResourceAllocationData $memory,
        public ?NodeResourceSnapshotData $resources,
        /** Whether Proxmox enforces guest firewalls on this node. Null until checked. */
        public ?bool $firewallEnforced = null,
        /** How its agent's last connection to the panel was verified. Null until it reports it. */
        public ?PanelTlsMode $panelTlsMode = null,
        /** Which of the panel's keys its agent has pinned. Null until it enrolls. */
        public ?PanelKeyStatus $panelKeyStatus = null,
        /** Whether its side of its cluster has quorum. Null outside a cluster. */
        public ?bool $hasQuorum = null,
    ) {}
}
