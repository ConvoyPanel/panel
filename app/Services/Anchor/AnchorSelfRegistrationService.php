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
 * from the key. Overcommit and relay start unset and are edited on the node. A
 * host that is a node already is turned away.
 *
 * Which address reaches the node is settled before the panel replies:
 * `anchor enroll` answers on port 2115 while it waits, and
 * {@see AgentAddressCheckService} tries the reported names and then the
 * address the request came from. A node no address reached is kept at the
 * latter and marked unreachable with what each address said, and the status
 * poll goes on trying it.
 */
class AnchorSelfRegistrationService
{
    /** Why an agent that cannot carry the panel's Proxmox calls is turned away. */
    public const OUTDATED_AGENT = "This version of Anchor can't carry the panel's Proxmox API calls. Update Anchor on this host and run the command again.";

    /** Why an agent that cannot answer the address check is turned away. */
    public const UNCHECKED_AGENT = "This version of Anchor can't answer the panel's address check. Update Anchor on this host and run the command again.";

    /**
     * Why an installation that can't check the panel's identity key is turned
     * away: the enrollment command pins it with `--panel-key`.
     */
    public const OUTDATED_PANEL_IDENTITY = 'Update Anchor on this host. This panel needs Anchor '
        .AnchorProtocol::PANEL_IDENTITY_ANCHOR_VERSION.' or later.';

    public function __construct(private AgentAddressCheckService $addressCheck) {}

    /**
     * @param  array<string, mixed>  $report
     * @return array{node: Node, check: AgentAddressCheck}
     *
     * @throws UnprocessableEntityHttpException when the key or the report cannot make a node
     */
    public function register(string $token, AnchorMode $mode, array $report, ?string $ca): array
    {
        // Checked before anything else so an invalid key costs nothing, and
        // again under the lock below.
        $this->usableKey($token, $mode);

        if ($mode === AnchorMode::RELAY) {
            throw new UnprocessableEntityHttpException(
                'Add the relay under Relays in the panel and run the command shown there.',
            );
        }

        self::ensureCurrentAgent($report);

        $name = Arr::get($report, 'pve_node_name');

        if (! is_string($name) || trim($name) === '') {
            throw new UnprocessableEntityHttpException(
                "Anchor could not read this host's Proxmox node name. Check that pve-cluster is running, then run the command again.",
            );
        }

        $name = trim($name);
        $addresses = $this->addresses($report);
        $this->ensureNewHost($name, $addresses, $ca);

        // Before the transaction: each address can take seconds, and the key's
        // row stays locked for as long as the transaction is open.
        $check = $this->addressCheck->find($addresses, $ca);
        // Where the node is kept when no address answered: the address the
        // request came from, never the reported hostname, which is often a
        // short name nothing resolves.
        $address = $check->address ?? $addresses[array_key_last($addresses)];

        $node = DB::transaction(function () use ($token, $mode, $report, $name, $address, $ca, $check) {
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
                'fqdn' => $address,
                'should_verify_tls' => true,
                // Also for a node that serves a public certificate, which may change.
                'tls_ca' => $ca,
                'socket_count' => max(1, (int) Arr::get($cpu, 'sockets', 1)),
                'core_count' => max(1, (int) Arr::get($cpu, 'cores', 1)),
                'cpu_count' => max(1, (int) Arr::get($cpu, 'threads', 1)),
                'memory' => max(1, (int) Arr::get($report, 'memory_bytes', 1)),
                'memory_overallocate' => 0,
                // Reached, but the Proxmox API not asked yet: the next status
                // poll does that.
                ...($check->reached() ? ['status' => NodeStatus::UNKNOWN] : [
                    'status' => NodeStatus::UNREACHABLE,
                    'status_code' => $check->failureCode(),
                    'status_message' => $check->failure(),
                    'status_checked_at' => now(),
                ]),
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

        return ['node' => $node, 'check' => $check];
    }

    /**
     * Turns away a host that is a node already, before the key is spent. A
     * second node for it would take over the agent, and the first one, with
     * all of its servers, would be unreachable from then on.
     *
     * It is the same host when its Proxmox name is, and the cluster's CA or
     * the address too. A name alone says little: every fresh install suggests
     * the same one.
     *
     * @param  non-empty-list<string>  $addresses
     *
     * @throws UnprocessableEntityHttpException
     */
    private function ensureNewHost(string $name, array $addresses, ?string $ca): void
    {
        $fingerprint = ClusterCaService::fingerprint($ca);
        $addresses = array_map(mb_strtolower(...), $addresses);

        $known = Node::query()->where('name', $name)->orderBy('id')->get()->first(
            fn (Node $node): bool => in_array(mb_strtolower($node->fqdn), $addresses, true)
                || ($fingerprint !== null && ClusterCaService::fingerprint($node->tls_ca) === $fingerprint),
        );

        if ($known !== null) {
            throw new UnprocessableEntityHttpException(
                "This host is already {$known->display_name} in Convoy. Open its Settings and use Install and enroll Anchor.",
            );
        }
    }

    /**
     * Turns away an agent too old for this panel, before anything is spent or
     * rotated, so the one already on the host keeps working and the command
     * works again once Anchor is updated.
     *
     * @param  array<string, mixed>  $report
     *
     * @throws UnprocessableEntityHttpException
     */
    public static function ensureCurrentAgent(array $report): void
    {
        if (! self::carriesProxmoxCalls($report)) {
            throw new UnprocessableEntityHttpException(self::OUTDATED_AGENT);
        }

        if (! self::answersAddressCheck($report)) {
            throw new UnprocessableEntityHttpException(self::UNCHECKED_AGENT);
        }

        self::ensurePanelIdentity($report);
    }

    /**
     * Turns away an agent or relay that doesn't check the panel's identity
     * key, before anything is spent or rotated.
     *
     * @param  array<string, mixed>  $report
     *
     * @throws UnprocessableEntityHttpException
     */
    public static function ensurePanelIdentity(array $report): void
    {
        $capabilities = Arr::get($report, 'capabilities');

        if (! is_array($capabilities) || ! in_array(AnchorProtocol::PANEL_IDENTITY_CAPABILITY, $capabilities, true)) {
            throw new UnprocessableEntityHttpException(self::OUTDATED_PANEL_IDENTITY);
        }
    }

    /**
     * Whether `anchor enroll` answers on port 2115 while the panel checks the
     * node's address.
     *
     * @param  array<string, mixed>  $report
     */
    public static function answersAddressCheck(array $report): bool
    {
        $capabilities = Arr::get($report, 'capabilities');

        return is_array($capabilities)
            && in_array(AnchorProtocol::ENROLL_REACHABILITY_CAPABILITY, $capabilities, true);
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
     * The addresses that might reach the agent, best first: the names the
     * machine reported, the one with a domain before its hostname, then the
     * address its request came from, which is last whenever the machine
     * reported a name.
     *
     * @param  array<string, mixed>  $report
     * @return non-empty-list<string>
     */
    private function addresses(array $report): array
    {
        $addresses = array_values(array_unique(array_filter([
            Arr::get($report, 'fqdn'),
            Arr::get($report, 'hostname'),
            Arr::get($report, 'observed_source_ip'),
        ], fn ($value): bool => is_string($value) && $value !== '')));

        if ($addresses === []) {
            throw new UnprocessableEntityHttpException('The panel could not tell which address this host has.');
        }

        return $addresses;
    }
}
