<?php

namespace App\Services\Servers;

use App\Data\Server\Migration\PortChangeData;
use App\Data\Server\PortForward\PortForwardData;
use App\Data\Server\PortForward\PortForwardSettingsData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Network\PortForwardProtocol;
use App\Enums\Network\PortForwardUnavailableReason;
use App\Facades\Audit;
use App\Jobs\Node\SyncPortForwardsJob;
use App\Models\Address;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\PortForward;
use App\Models\Server;
use App\Models\SystemActor;
use App\Support\Anchor\AnchorPortForwardProtocol;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use IPLib\Factory;
use IPLib\Range\Type as RangeType;
use Spatie\LaravelData\DataCollection;
use Throwable;

class PortForwardService
{
    public function __construct(private ConnectionInterface $connection) {}

    public function settings(Server $server): PortForwardSettingsData
    {
        $interface = $server->networkInterface;
        $forwards = $server->portForwards()->orderBy('public_port')->get();

        return new PortForwardSettingsData(
            unavailableReason: $this->unavailableReason($server),
            rangeStart: $interface?->port_forward_start,
            rangeEnd: $interface?->port_forward_end,
            limit: $interface?->port_forward_limit,
            publicAddress: $this->publicAddress($server),
            privateAddress: $this->privateAddress($server)?->ip,
            forwards: PortForwardData::collect(
                $forwards->map(fn (PortForward $forward): PortForwardData => PortForwardData::fromModel($forward)),
                DataCollection::class,
            ),
        );
    }

    /** The address a server's forwards answer on, or null when it has no forwards or none is known. */
    public function publicAddress(Server $server): ?string
    {
        return $server->networkInterface === null ? null : $this->publicAddressOf($server->networkInterface, $server->node);
    }

    private function publicAddressOf(NetworkInterface $interface, Node $node): ?string
    {
        return $interface->forwardsPorts()
            ? ($interface->public_address ?: $this->publicNodeAddress($node))
            : null;
    }

    /**
     * The address the panel reaches the node at, when customers can reach it there too. A panel
     * can talk to its nodes over a private network or a VPN such as Tailscale, and that address
     * would be shown to customers as the one their forward answers on.
     */
    private function publicNodeAddress(Node $node): ?string
    {
        $address = Factory::parseAddressString(trim($node->fqdn, '[]'));

        if ($address !== null) {
            return $address->getRangeType() === RangeType::T_PUBLIC ? $node->fqdn : null;
        }

        $isPrivateName = ! Str::contains($node->fqdn, '.')
            || Str::endsWith(Str::lower($node->fqdn), ['.ts.net', '.local', '.lan', '.internal', '.home.arpa']);

        return $isPrivateName ? null : $node->fqdn;
    }

    public function unavailableReason(Server $server): ?PortForwardUnavailableReason
    {
        if (! $server->networkInterface?->forwardsPorts()) {
            return PortForwardUnavailableReason::NOT_ENABLED;
        }

        if (! $server->node->anchorCan(AnchorPortForwardProtocol::CAPABILITY)) {
            return PortForwardUnavailableReason::NO_AGENT;
        }

        if ($this->privateAddress($server) === null) {
            return PortForwardUnavailableReason::NO_ADDRESS;
        }

        return null;
    }

    /**
     * @throws ValidationException
     * @throws Throwable
     */
    public function create(
        Server $server,
        PortForwardProtocol $protocol,
        ?int $publicPort,
        int $privatePort,
        ?string $description,
    ): PortForward {
        $forward = $this->connection->transaction(function () use ($server, $protocol, $publicPort, $privatePort, $description) {
            $this->lockNode($server);
            $this->assertAvailable($server);

            $limit = $server->networkInterface->port_forward_limit;

            if ($limit !== null && $server->portForwards()->count() >= $limit) {
                throw ValidationException::withMessages([
                    'public_port' => __('This server can have :limit port forwards.', ['limit' => $limit]),
                ]);
            }

            $publicPort ??= $this->firstFreePort($server, $protocol);
            $this->assertPortFree($server, $protocol, $publicPort);

            return $server->portForwards()->create([
                'protocol' => $protocol,
                'public_port' => $publicPort,
                'private_port' => $privatePort,
                'description' => $description,
            ]);
        });

        dispatch(new SyncPortForwardsJob($server->node_id))->afterCommit();

        return $forward;
    }

    /**
     * @throws ValidationException
     * @throws Throwable
     */
    public function update(
        PortForward $forward,
        PortForwardProtocol $protocol,
        int $publicPort,
        int $privatePort,
        ?string $description,
    ): PortForward {
        $server = $forward->server;

        $this->connection->transaction(function () use ($server, $forward, $protocol, $publicPort, $privatePort, $description) {
            $this->lockNode($server);
            $this->assertAvailable($server);
            $this->assertPortFree($server, $protocol, $publicPort, ignore: $forward);

            $forward->update([
                'protocol' => $protocol,
                'public_port' => $publicPort,
                'private_port' => $privatePort,
                'description' => $description,
            ]);
        });

        dispatch(new SyncPortForwardsJob($server->node_id))->afterCommit();

        return $forward;
    }

    public function delete(PortForward $forward): void
    {
        $nodeId = $forward->server->node_id;

        $forward->delete();

        dispatch(new SyncPortForwardsJob($nodeId))->afterCommit();
    }

    /**
     * Fit a server's forwards to the node it has moved to. Ports belong to a
     * node, so one the new bridge doesn't hand out, or that another server
     * there has, is replaced with a free one. A forward goes only when the
     * range has none left.
     *
     * On a bridge without port forwarding they are kept, unused, for when the
     * server is moved to one that has it.
     */
    public function relocate(Server $server, Node $previous): void
    {
        if (! $server->portForwards()->exists()) {
            return;
        }

        if ($server->networkInterface?->forwardsPorts()) {
            $this->connection->transaction(function () use ($server) {
                $this->lockNode($server);

                $forwards = $server->portForwards()->orderBy('public_port')->get();
                $ports = $this->portsOn($server->networkInterface, $forwards);

                $forwards->each(fn (PortForward $forward) => $this->movePort($server, $forward, $ports[$forward->id]));
            });
        }

        foreach (array_unique([$previous->id, $server->node_id]) as $nodeId) {
            dispatch(new SyncPortForwardsJob($nodeId))->afterCommit();
        }
    }

    /**
     * What moving the server to this bridge does to its forwards: only those
     * that answer somewhere else afterwards, or nowhere.
     *
     * @return list<PortChangeData>
     */
    public function changesOn(Server $server, ?NetworkInterface $interface): array
    {
        $forwards = $server->portForwards()->orderBy('public_port')->get();

        // One that isn't in use now has nothing to lose.
        if ($forwards->isEmpty() || ! $server->networkInterface?->forwardsPorts() || $interface === null) {
            return [];
        }

        return $this->changes($server, $forwards, $interface, $interface->forwardsPorts() ? $this->portsOn($interface, $forwards) : []);
    }

    /**
     * Relocate the forwards of a server that was moved, and say what became of
     * them. `$before` is the server as it was, with the network and node it had.
     *
     * @return list<PortChangeData>
     */
    public function follow(Server $server, Server $before): array
    {
        $forwards = $server->portForwards()->orderBy('public_port')->get();

        $this->relocate($server, $before->node);

        if (! $before->networkInterface?->forwardsPorts()) {
            return [];
        }

        $interface = $server->networkInterface;

        return $this->changes(
            $before,
            $forwards,
            $interface,
            $interface?->forwardsPorts() ? $server->portForwards()->pluck('public_port', 'id')->all() : [],
        );
    }

    /**
     * @param  Collection<int, PortForward>  $forwards  as they were
     * @param  array<int, ?int>  $ports  the port each has on the new network, by its id
     * @return list<PortChangeData>
     */
    private function changes(Server $server, Collection $forwards, ?NetworkInterface $interface, array $ports): array
    {
        $from = $this->publicAddress($server);
        $to = $interface === null ? null : $this->publicAddressOf($interface, $interface->node);

        return $forwards
            ->map(fn (PortForward $forward): PortChangeData => new PortChangeData(
                protocol: $forward->protocol,
                privatePort: $forward->private_port,
                from: self::endpoint($from, $forward->public_port),
                to: isset($ports[$forward->id]) ? self::endpoint($to, $ports[$forward->id]) : null,
            ))
            ->reject(fn (PortChangeData $change): bool => $change->from === $change->to)
            ->values()
            ->all();
    }

    /** An address and port as people type them, or the port alone when no address is known. */
    private static function endpoint(?string $address, int $port): string
    {
        return match (true) {
            $address === null => (string) $port,
            str_contains($address, ':') => '['.trim($address, '[]')."]:{$port}",
            default => "{$address}:{$port}",
        };
    }

    /**
     * The public port each forward gets on a bridge: its own when the bridge
     * hands it out and no server of that node has it, another free one
     * otherwise, or null when the range has none left.
     *
     * @param  Collection<int, PortForward>  $forwards  of one server
     * @return array<int, ?int> by the forward's id
     */
    private function portsOn(NetworkInterface $interface, Collection $forwards): array
    {
        /** @var array<string, array<int, true>> $taken the ports in use, by transport */
        $taken = [];
        $take = function (PortForward $forward, int $port) use (&$taken): void {
            foreach ($forward->protocol->transports() as $transport) {
                $taken[$transport->value][$port] = true;
            }
        };

        PortForward::query()
            ->whereKeyNot($forwards->modelKeys())
            ->whereHas('server', fn ($query) => $query->where('node_id', $interface->node_id))
            ->get()
            ->each(fn (PortForward $forward) => $take($forward, $forward->public_port));

        $isFree = function (PortForward $forward, int $port) use (&$taken, $interface): bool {
            return $port >= $interface->port_forward_start
                && $port <= $interface->port_forward_end
                && collect($forward->protocol->transports())
                    ->every(fn (PortForwardProtocol $transport): bool => ! isset($taken[$transport->value][$port]));
        };

        // Those that keep their port first, so none of them loses it to another.
        [$keeping, $moving] = $forwards->partition(fn (PortForward $forward): bool => $isFree($forward, $forward->public_port));
        $ports = [];

        foreach ($keeping as $forward) {
            $ports[$forward->id] = $forward->public_port;
            $take($forward, $forward->public_port);
        }

        foreach ($moving as $forward) {
            $port = $interface->port_forward_start;

            while ($port <= $interface->port_forward_end && ! $isFree($forward, $port)) {
                $port++;
            }

            $ports[$forward->id] = $port <= $interface->port_forward_end ? $port : null;
            $take($forward, $port);
        }

        return $ports;
    }

    private function movePort(Server $server, PortForward $forward, ?int $port): void
    {
        $previous = $forward->public_port;

        if ($port === $previous) {
            return;
        }

        $port === null ? $forward->delete() : $forward->update(['public_port' => $port]);

        Audit::record(
            $forward->exists ? AuditEvent::SERVER_PORT_FORWARD_UPDATED : AuditEvent::SERVER_PORT_FORWARD_DELETED,
            $server,
            [
                'protocol' => $forward->protocol->value,
                'public_port' => $forward->public_port,
                'private_port' => $forward->private_port,
                'previous_public_port' => $previous,
            ],
            SystemActor::instance(),
        );
    }

    private function privateAddress(Server $server): ?Address
    {
        return $server->primaryIPv4Address
            ?? Address::query()->where('server_id', $server->id)->withIPv4()->orderBy('id')->first();
    }

    /** Serializes port choices on a node, so two requests can't take the same one. */
    private function lockNode(Server $server): void
    {
        Node::query()->whereKey($server->node_id)->lockForUpdate()->first();
    }

    /**
     * @throws ValidationException
     */
    private function assertAvailable(Server $server): void
    {
        $reason = $this->unavailableReason($server);

        if ($reason !== null) {
            throw ValidationException::withMessages([
                'public_port' => match ($reason) {
                    PortForwardUnavailableReason::NOT_ENABLED => __('Port forwarding isn’t available for this server.'),
                    PortForwardUnavailableReason::NO_AGENT => __('Port forwarding isn’t available on this server’s node.'),
                    PortForwardUnavailableReason::NO_ADDRESS => __('This server has no IPv4 address to forward to.'),
                },
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function assertPortFree(Server $server, PortForwardProtocol $protocol, int $port, ?PortForward $ignore = null): void
    {
        $interface = $server->networkInterface;

        if ($port < $interface->port_forward_start || $port > $interface->port_forward_end) {
            throw ValidationException::withMessages([
                'public_port' => __('Pick a port from :first to :last.', ['first' => $interface->port_forward_start, 'last' => $interface->port_forward_end]),
            ]);
        }

        if (in_array($port, $this->takenPorts($server, $protocol, $ignore), true)) {
            throw ValidationException::withMessages([
                'public_port' => __('Port :port is already forwarded on this node.', ['port' => $port]),
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function firstFreePort(Server $server, PortForwardProtocol $protocol): int
    {
        $interface = $server->networkInterface;
        $taken = array_flip($this->takenPorts($server, $protocol));

        for ($port = $interface->port_forward_start; $port <= $interface->port_forward_end; $port++) {
            if (! isset($taken[$port])) {
                return $port;
            }
        }

        throw ValidationException::withMessages([
            'public_port' => __('Every port in this node’s range is taken.'),
        ]);
    }

    /**
     * Public ports on the server's node already forwarded for a protocol that
     * overlaps this one. Ports belong to the node, not the bridge.
     *
     * @return list<int>
     */
    private function takenPorts(Server $server, PortForwardProtocol $protocol, ?PortForward $ignore = null): array
    {
        $overlapping = collect(PortForwardProtocol::cases())
            ->filter(fn (PortForwardProtocol $other) => $other->overlaps($protocol))
            ->map(fn (PortForwardProtocol $other): string => $other->value)
            ->values()
            ->all();

        return PortForward::query()
            ->whereHas('server', fn ($query) => $query->where('node_id', $server->node_id))
            ->whereIn('protocol', $overlapping)
            ->when($ignore, fn ($query) => $query->whereKeyNot($ignore->id))
            ->pluck('public_port')
            ->map(fn ($port): int => (int) $port)
            ->all();
    }
}
