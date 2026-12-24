<?php

namespace App\Services\Servers;

use App\Enums\Network\PortForwardProtocol;
use App\Models\Address;
use App\Models\PortForward;
use App\Models\Server;
use IPLib\Factory;
use IPLib\Range\Type as RangeType;

class ConnectAddressService
{
    /** SSH, then Remote Desktop. */
    private const SIGN_IN_PORTS = [22, 3389];

    public function __construct(private PortForwardService $portForwards) {}

    /**
     * The one address people reach the server at: a public one, IPv4 first. A server behind the
     * node's address is reached through its forward to SSH or Remote Desktop, written with the
     * port. One with only a private address answers with that.
     *
     * Reads `addresses`, `networkInterface`, `portForwards` and `node`, so a list loads them.
     */
    public function for(Server $server): ?string
    {
        $primaries = [$server->primary_ipv4_address_id, $server->primary_ipv6_address_id];
        $addresses = $server->addresses->sortBy(fn (Address $address) => [
            // By its look: `version` would load the block of every address in a list.
            str_contains($address->ip, ':') ? 1 : 0,
            in_array($address->id, $primaries, true) ? 0 : 1,
            $address->id,
        ]);

        $public = $addresses->first(
            fn (Address $address) => Factory::parseAddressString($address->ip)?->getRangeType() === RangeType::T_PUBLIC,
        );

        return $public->ip ?? $this->forwarded($server) ?? $addresses->first()?->ip;
    }

    private function forwarded(Server $server): ?string
    {
        $forward = $server->portForwards
            ->filter(fn (PortForward $forward) => $forward->protocol !== PortForwardProtocol::UDP
                && $forward->refused_reason === null
                && in_array($forward->private_port, self::SIGN_IN_PORTS, true))
            ->sortBy('private_port')
            ->first();

        $host = $forward === null ? null : $this->portForwards->publicAddress($server);

        return $host === null ? null : "{$host}:{$forward->public_port}";
    }
}
