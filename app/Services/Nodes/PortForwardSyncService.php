<?php

namespace App\Services\Nodes;

use App\Enums\Network\AddressVersion;
use App\Enums\Network\PortForwardProtocol;
use App\Models\Address;
use App\Models\Node;
use App\Models\PortForward;
use App\Services\Anchor\AnchorPortForwardClient;
use App\Support\Anchor\AnchorPortForwardProtocol;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Keeps a node's agent applying exactly the port forwards the panel holds for
 * it. Each push is the full set, so a missed change is fixed by the next one.
 */
class PortForwardSyncService
{
    public function __construct(private AnchorPortForwardClient $client) {}

    /**
     * The forwards the node should apply, one entry per transport protocol.
     *
     * A forward counts only while its server sits on a bridge with port
     * forwarding on and has an IPv4 address to send the traffic to.
     *
     * @return list<array{protocol: string, port: int, destination: string, destination_port: int, address?: string}>
     */
    public function desiredFor(Node $node): array
    {
        /** @var array<string, array{protocol: string, port: int, destination: string, destination_port: int, address?: string}> $entries */
        $entries = [];
        $takesAddress = $node->anchorCan(AnchorPortForwardProtocol::ADDRESS_CAPABILITY);

        PortForward::query()
            ->whereHas('server', fn ($query) => $query
                ->where('node_id', $node->id)
                ->whereHas('networkInterface', fn ($query) => $query
                    ->whereNotNull('port_forward_start')
                    ->whereNotNull('port_forward_end')))
            ->with(['server.primaryIPv4Address', 'server.addresses', 'server.networkInterface'])
            ->orderBy('public_port')
            ->get()
            ->each(function (PortForward $forward) use (&$entries, $takesAddress) {
                $server = $forward->server;
                $address = $server->primaryIPv4Address
                    ?? $server->addresses->first(fn (Address $address): bool => $address->version === AddressVersion::IPv4);

                if ($address === null) {
                    return;
                }

                // The public address, when it is one: the bridge can name a host instead. Without
                // it the forward answers on every address the node has.
                $public = $takesAddress
                    ? filter_var($server->networkInterface?->public_address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                    : false;

                foreach ($forward->protocol->transports() as $transport) {
                    $key = "{$transport->value}:{$forward->public_port}";

                    // The first claim on a port wins; validation keeps this from happening.
                    $entries[$key] ??= [
                        'protocol' => $transport->value,
                        'port' => $forward->public_port,
                        'destination' => $address->ip,
                        'destination_port' => $forward->private_port,
                        ...($public === false ? [] : ['address' => $public]),
                    ];
                }
            });

        ksort($entries, SORT_NATURAL);

        return array_slice(array_values($entries), 0, AnchorPortForwardProtocol::MAX_ENTRIES);
    }

    /**
     * Pushes the node's forwards to its agent unless the agent already has
     * this exact set. Returns false when the node's agent can't take them.
     */
    public function sync(Node $node, bool $force = false): bool
    {
        if (! $node->anchorCan(AnchorPortForwardProtocol::CAPABILITY)) {
            return false;
        }

        $body = json_encode(['forwards' => $this->desiredFor($node)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        // With when it enrolled: one enrolled again was often installed again, and has none of them.
        $hash = hash('sha256', $body.$node->agent_enrolled_at?->getTimestamp());
        $key = "node:{$node->id}:port-forwards-applied";

        if (! $force && Cache::get($key) === $hash) {
            return true;
        }

        $refused = $this->client->apply($node, $body);

        $this->recordRefused($node, $refused);

        // Sent again by the scheduled sync while something is refused: the port may come free.
        $refused === [] ? Cache::forever($key, $hash) : Cache::forget($key);

        return true;
    }

    /** @param  list<array{protocol: string, port: int, reason: string}>  $refused */
    private function recordRefused(Node $node, array $refused): void
    {
        $reasons = collect($refused)->mapWithKeys(fn (array $entry): array => ["{$entry['protocol']}:{$entry['port']}" => $entry['reason']]);

        PortForward::query()
            ->whereHas('server', fn ($query) => $query->where('node_id', $node->id))
            ->when($reasons->isEmpty(), fn ($query) => $query->whereNotNull('refused_reason'))
            ->get()
            ->each(function (PortForward $forward) use ($reasons) {
                $reason = collect($forward->protocol->transports())
                    ->map(fn (PortForwardProtocol $transport) => $reasons->get("{$transport->value}:{$forward->public_port}"))
                    ->first(fn (?string $reason): bool => $reason !== null);

                $forward->update(['refused_reason' => $reason === null ? null : Str::limit($reason, 250)]);
            });
    }
}
