<?php

namespace App\Data\Node\Connectivity;

use App\Support\OpenApi\Unwrapped;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/**
 * Every way the panel, the node's agent and a browser reach each other, with
 * the overrides that shape them, for the node page's connectivity card.
 *
 * `rows` is built `->withoutWrapping()`, or it picks up the response's `data`
 * wrapper a second time.
 */
class NodeConnectivityData extends Data
{
    public function __construct(
        public bool $hasAgent,
        /** @var DataCollection<int, ConnectivityRowData> */
        #[Unwrapped]
        public DataCollection $rows,
        /** The relay consoles go through, or null when browsers reach the agent directly. */
        public ?int $relayId,
        public ?string $relayName,
        /** Whether that relay is the panel-wide default rather than one set on this node. */
        public bool $relayIsDefault,
        public ?string $agentUrlOverride,
        public ?string $panelUrlOverride,
    ) {}
}
