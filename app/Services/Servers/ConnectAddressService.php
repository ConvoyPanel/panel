<?php

namespace App\Services\Servers;

use App\Data\Server\ConnectAddressData;
use App\Enums\Network\PortForwardProtocol;
use App\Enums\Server\ConnectAddressKind;
use App\Models\Address;
use App\Models\PortForward;
use App\Models\Server;
use Illuminate\Support\Collection;
use IPLib\Factory;
use IPLib\Range\Type as RangeType;

/** Reads `addresses`, `networkInterface`, `portForwards` and `node`, so a list loads them. */
class ConnectAddressService
{
    /** SSH, then Remote Desktop. */
    private const SIGN_IN_PORTS = [22, 3389];

    /** The ranges nobody outside the server's own network reaches. */
    private const PRIVATE_RANGES = [
        RangeType::T_PRIVATENETWORK,
        RangeType::T_CGNAT,
        RangeType::T_LINKLOCAL,
        RangeType::T_LINKLOCAL_UNICAST,
        RangeType::T_LOOPBACK,
    ];

    public function __construct(private PortForwardService $portForwards) {}

    /**
     * The one address people reach the server at: a public one, IPv4 first. A server behind the
     * node's address is reached through its forward to SSH or Remote Desktop, written with the
     * port. One with only a private address answers with that.
     */
    public function for(Server $server): ?string
    {
        return $this->all($server)[0]->value ?? null;
    }

    /**
     * Every address and port forward of the server, the one from `for()` first.
     *
     * @return list<ConnectAddressData>
     */
    public function all(Server $server): array
    {
        $primaries = [$server->primary_ipv4_address_id, $server->primary_ipv6_address_id];

        [$private, $public] = $server->addresses
            ->sortBy(fn (Address $address): array => [
                // By its look: `version` would load the block of every address in a list.
                str_contains($address->ip, ':') ? 1 : 0,
                in_array($address->id, $primaries, true) ? 0 : 1,
                $address->id,
            ])
            ->map(fn (Address $address): ConnectAddressData => new ConnectAddressData(
                kind: $this->isPrivate($address->ip) ? ConnectAddressKind::PRIVATE : ConnectAddressKind::PUBLIC,
                value: $address->ip,
            ))
            ->partition(fn (ConnectAddressData $address): bool => $address->kind === ConnectAddressKind::PRIVATE);

        [$signIn, $forwards] = $this->forwards($server)->partition(
            fn (ConnectAddressData $forward): bool => $forward->protocol !== PortForwardProtocol::UDP
                && in_array($forward->port, self::SIGN_IN_PORTS, true),
        );

        return [...$public, ...$signIn, ...$private, ...$forwards];
    }

    private function isPrivate(string $ip): bool
    {
        return in_array(Factory::parseAddressString($ip)?->getRangeType(), self::PRIVATE_RANGES, true);
    }

    /** @return Collection<int, ConnectAddressData> */
    private function forwards(Server $server): Collection
    {
        $forwards = $server->portForwards
            ->filter(fn (PortForward $forward): bool => $forward->refused_reason === null)
            ->sortBy([['private_port', 'asc'], ['public_port', 'asc']]);

        $host = $forwards->isEmpty() ? null : $this->portForwards->publicAddress($server);

        if ($host === null) {
            return collect();
        }

        // An IPv6 address goes in brackets before a port, as in a URL.
        $host = str_contains($host, ':') && ! str_starts_with($host, '[') ? "[{$host}]" : $host;

        return $forwards->toBase()->map(fn (PortForward $forward): ConnectAddressData => new ConnectAddressData(
            kind: ConnectAddressKind::FORWARD,
            value: "{$host}:{$forward->public_port}",
            port: $forward->private_port,
            protocol: $forward->protocol,
        ));
    }
}
