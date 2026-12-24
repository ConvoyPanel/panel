<?php

namespace App\Data\Server\Firewall;

use App\Models\FirewallPolicySync;
use Spatie\LaravelData\Data;

/** A node that couldn't be given the latest change to a firewall policy. */
class UnappliedNodeData extends Data
{
    public function __construct(
        public int $id,
        public string $name,
        /** What Proxmox said, in English. Null when the node didn't answer. */
        public ?string $error,
    ) {}

    public static function fromModel(FirewallPolicySync $sync): self
    {
        return new self(
            id: $sync->node_id,
            name: $sync->node->display_name,
            error: $sync->error,
        );
    }
}
