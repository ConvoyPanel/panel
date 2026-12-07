<?php

namespace App\Services\Anchor;

use App\Enums\Anchor\AnchorMode;
use App\Enums\Node\NodeStatus;
use App\Models\AnchorEnrollmentKey;
use App\Models\Node;
use App\Support\Anchor\AnchorProtocol;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Turns "a machine presented a valid key" into a node.
 *
 * The agent reports the host's hardware and holds the API token the panel's
 * Proxmox calls go through, so there is nothing left to ask anyone. Tags come
 * from the key. Overcommit and relay start unset and are edited on the node.
 *
 * Which address reaches the node is not settled here. The agent only starts
 * serving after it has enrolled, so there is nothing to try yet. The node
 * keeps the addresses worth trying, and the first status poll after the agent
 * checks in finds the one that works ({@see NodeAddressDiscoveryService}).
 */
class AnchorSelfRegistrationService
{
    /** Why an agent that cannot carry the panel's Proxmox calls is turned away. */
    public const OUTDATED_AGENT = "This version of Anchor can't carry the panel's Proxmox API calls. Update Anchor on this host and run the command again.";

    /**
     * @param  array<string, mixed>  $report
     *
     * @throws UnprocessableEntityHttpException when the key or the report cannot make a node
     */
    public function register(string $token, AnchorMode $mode, array $report, ?string $ca): Node
    {
        // Checked before anything else so an invalid key costs nothing, and
        // again under the lock below.
        $this->usableKey($token, $mode);

        if ($mode === AnchorMode::RELAY) {
            throw new UnprocessableEntityHttpException(
                'Add the relay under Relays in the panel and run the command shown there.',
            );
        }

        if (! self::carriesProxmoxCalls($report)) {
            throw new UnprocessableEntityHttpException(self::OUTDATED_AGENT);
        }

        $name = Arr::get($report, 'pve_node_name');

        if (! is_string($name) || trim($name) === '') {
            throw new UnprocessableEntityHttpException(
                "Anchor could not read this host's Proxmox node name. Check that pve-cluster is running, then run the command again.",
            );
        }

        $name = trim($name);
        $addresses = $this->addresses($report);

        return DB::transaction(function () use ($token, $mode, $report, $name, $addresses, $ca) {
            /*
             * Locked because two machines booting from one image present the
             * same single-use key at the same moment. Without it both read
             * `uses = 0` and both get in, which makes max_uses a suggestion.
             */
            $key = $this->usableKey($token, $mode, lock: true);
            $cpu = Arr::get($report, 'cpu') ?? [];
            $hostname = Arr::get($report, 'hostname');

            $node = Node::create([
                'name' => Str::limit($name, 191, ''),
                'display_name' => Str::limit(is_string($hostname) && $hostname !== '' ? $hostname : $name, 191, ''),
                'tags' => $key->tags ?? [],
                'fqdn' => $addresses[0],
                'address_candidates' => $addresses,
                'should_verify_tls' => true,
                'tls_ca' => $ca,
                'socket_count' => max(1, (int) Arr::get($cpu, 'sockets', 1)),
                'core_count' => max(1, (int) Arr::get($cpu, 'cores', 1)),
                'cpu_count' => max(1, (int) Arr::get($cpu, 'threads', 1)),
                'memory' => max(1, (int) Arr::get($report, 'memory_bytes', 1)),
                'memory_overallocate' => 0,
                // Not asked yet: the agent has not started.
                'status' => NodeStatus::UNKNOWN,
                'agent_uuid' => (string) Str::uuid(),
                'agent_secret' => Str::random(64),
                'agent_enrollment_key_id' => $key->id,
                'agent_reported_facts' => $report,
                'agent_enrolled_at' => now(),
                'agent_version' => Arr::get($report, 'version'),
                'agent_protocol_min' => Arr::get($report, 'protocol.min'),
                'agent_protocol_max' => Arr::get($report, 'protocol.max'),
                'agent_capabilities' => Arr::get($report, 'capabilities'),
            ]);

            $key->increment('uses');
            $key->forceFill(['last_used_at' => now()])->save();

            return $node;
        });
    }

    /**
     * Whether the enrolling build carries the panel's Proxmox calls. The panel
     * has no other way to reach a node's API, so it does not take an agent
     * that cannot.
     *
     * @param  array<string, mixed>  $report
     */
    public static function carriesProxmoxCalls(array $report): bool
    {
        $capabilities = Arr::get($report, 'capabilities');

        return is_array($capabilities)
            && in_array(AnchorProtocol::PVE_PROXY_CAPABILITY, $capabilities, true);
    }

    private function usableKey(string $token, AnchorMode $mode, bool $lock = false): AnchorEnrollmentKey
    {
        $query = AnchorEnrollmentKey::query()->where('token_hash', hash('sha256', $token));
        $key = ($lock ? $query->lockForUpdate() : $query)->first();

        if ($key === null || ! $key->isUsable()) {
            // One message for "no such key", "revoked", "expired" and "used
            // up": the presenter is unauthenticated, and which of those it is
            // tells them something they have not earned the right to know.
            throw new UnprocessableEntityHttpException('The enrollment key is invalid or expired.');
        }

        if (! $key->permits($mode)) {
            throw new UnprocessableEntityHttpException(
                "This enrollment key does not admit an installation in {$mode->value} mode.",
            );
        }

        return $key;
    }

    /**
     * The addresses that might reach the agent, best first: the hostname the
     * machine reported, then the address its request came from.
     *
     * @param  array<string, mixed>  $report
     * @return non-empty-list<string>
     */
    private function addresses(array $report): array
    {
        $addresses = array_values(array_unique(array_filter([
            Arr::get($report, 'hostname'),
            Arr::get($report, 'observed_source_ip'),
        ], fn ($value) => is_string($value) && $value !== '')));

        if ($addresses === []) {
            throw new UnprocessableEntityHttpException('The panel could not tell which address this host has.');
        }

        return $addresses;
    }
}
