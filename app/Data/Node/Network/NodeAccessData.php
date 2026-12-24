<?php

namespace App\Data\Node\Network;

use App\Enums\Node\Network\NodeAccess;
use Spatie\LaravelData\Data;

/** What the servers on a bridge can reach on the node itself. */
class NodeAccessData extends Data
{
    public function __construct(
        public NodeAccess $state,
        /** Why Anchor couldn't block it, in its own words. */
        public ?string $error,
        /** Whether the node's Anchor is new enough to block it. */
        public bool $canBlock,
        /** How many servers a waiting block waits for. */
        public int $waitingServersCount,
        /**
         * Addresses that keep access to Anchor and Proxmox while it is blocked.
         *
         * @var list<string>
         */
        public array $allowedAddresses,
        /** A NAT rule on the node that lets these servers into its tailnet with the node's own address. */
        public ?string $tailnetRule,
        /**
         * Whether servers that are kept apart still reach each other by way of the node, because
         * its Anchor is too old to stop that or couldn't.
         */
        public bool $isSeparationIncomplete,
    ) {}
}
