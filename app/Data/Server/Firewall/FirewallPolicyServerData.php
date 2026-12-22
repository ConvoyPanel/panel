<?php

namespace App\Data\Server\Firewall;

use App\Models\Server;
use Spatie\LaravelData\Data;

/**
 * A server named on a firewall policy, such as one it exempts.
 */
class FirewallPolicyServerData extends Data
{
    public function __construct(
        public string $uuid,
        public string $name,
        public string $hostname,
    ) {}

    public static function fromModel(Server $server): self
    {
        return new self(uuid: $server->uuid, name: $server->name, hostname: $server->hostname);
    }
}
