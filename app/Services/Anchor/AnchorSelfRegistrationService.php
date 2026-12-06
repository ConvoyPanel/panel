<?php

namespace App\Services\Anchor;

use App\Enums\Anchor\AnchorMode;
use App\Enums\Node\ConnectionErrorCode;
use App\Enums\Node\NodeStatus;
use App\Models\AnchorEnrollmentKey;
use App\Models\Node;
use App\Services\Nodes\NodeConnectionTestService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Turns "a machine presented a valid key" into a node.
 *
 * The agent reports the host's hardware and hands over an API token it created
 * on the host, so there is nothing left to ask anyone. Tags come from the key.
 * Overcommit and relay start unset and are edited on the node.
 *
 * The node is created even when the panel cannot reach the Proxmox API yet. It
 * shows as unreachable with the reason, and its address can be corrected in
 * node settings. Refusing the enrollment instead would leave nothing to fix.
 */
class AnchorSelfRegistrationService
{
    private const PROXMOX_PORT = 8006;

    private const AGENT_PORT = 2115;

    public function __construct(private NodeConnectionTestService $connections) {}

    /**
     * @param  array<string, mixed>  $report
     * @param  array{id: string, secret: string}|null  $proxmoxToken
     *
     * @throws UnprocessableEntityHttpException when the key or the report cannot make a node
     */
    public function register(string $token, AnchorMode $mode, array $report, ?array $proxmoxToken, ?string $ca): Node
    {
        // Checked before anything else so an invalid key costs nothing, and
        // again under the lock below.
        $this->usableKey($token, $mode);

        if ($mode === AnchorMode::RELAY) {
            throw new UnprocessableEntityHttpException(
                'Add the relay under Relays in the panel and run the command shown there.',
            );
        }

        if ($proxmoxToken === null) {
            throw new UnprocessableEntityHttpException(
                'Anchor did not send a Proxmox API token. Update Anchor on this host and run the command again.',
            );
        }

        $name = Arr::get($report, 'pve_node_name');

        if (! is_string($name) || trim($name) === '') {
            throw new UnprocessableEntityHttpException(
                "Anchor could not read this host's Proxmox node name. Check that pve-cluster is running, then run the command again.",
            );
        }

        $name = trim($name);
        $connection = $this->connect($name, $report, $proxmoxToken, $ca);

        return DB::transaction(function () use ($token, $mode, $report, $proxmoxToken, $name, $connection) {
            /*
             * Locked because two machines booting from one image present the
             * same single-use key at the same moment. Without it both read
             * `uses = 0` and both get in, which makes max_uses a suggestion.
             */
            $key = $this->usableKey($token, $mode, lock: true);
            $cpu = Arr::get($report, 'cpu') ?? [];
            $hostname = Arr::get($report, 'hostname');
            $online = $connection['error'] === null;

            $node = Node::create([
                'name' => Str::limit($name, 191, ''),
                'display_name' => Str::limit(is_string($hostname) && $hostname !== '' ? $hostname : $name, 191, ''),
                'tags' => $key->tags ?? [],
                'fqdn' => $connection['fqdn'],
                'port' => self::PROXMOX_PORT,
                'should_verify_tls' => true,
                'tls_ca' => $connection['ca'],
                'token_id' => $proxmoxToken['id'],
                'token_secret' => $proxmoxToken['secret'],
                'socket_count' => max(1, (int) Arr::get($cpu, 'sockets', 1)),
                'core_count' => max(1, (int) Arr::get($cpu, 'cores', 1)),
                'cpu_count' => max(1, (int) Arr::get($cpu, 'threads', 1)),
                'memory' => max(1, (int) Arr::get($report, 'memory_bytes', 1)),
                'memory_overallocate' => 0,
                'status' => $online ? NodeStatus::ONLINE : NodeStatus::UNREACHABLE,
                'status_code' => $connection['error'],
                'status_message' => $connection['message'],
                'status_checked_at' => now(),
                'last_seen_at' => $online ? now() : null,
                'agent_uuid' => (string) Str::uuid(),
                'agent_secret' => Str::random(64),
                'agent_public_url' => 'https://'.$connection['fqdn'].':'.self::AGENT_PORT,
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
     * Finds an address and certificate trust that reach the Proxmox API.
     *
     * Tries the hostname the machine reported, then the address its request
     * came from. For each, the system trust store first (a host with a public
     * certificate), then the cluster CA the agent sent (Proxmox's default
     * self-signed setup). When nothing works, the first address is kept with
     * the first failure.
     *
     * @param  array<string, mixed>  $report
     * @param  array{id: string, secret: string}  $token
     * @return array{fqdn: string, ca: ?string, error: ?ConnectionErrorCode, message: ?string}
     */
    private function connect(string $name, array $report, array $token, ?string $ca): array
    {
        $candidates = array_values(array_unique(array_filter([
            Arr::get($report, 'hostname'),
            Arr::get($report, 'observed_source_ip'),
        ], fn ($value) => is_string($value) && $value !== '')));

        if ($candidates === []) {
            throw new UnprocessableEntityHttpException('The panel could not tell which address this host has.');
        }

        $first = null;

        foreach ($candidates as $fqdn) {
            foreach (array_values(array_unique([null, $ca])) as $trust) {
                $result = $this->connections->handle(new Node([
                    'name' => $name,
                    'fqdn' => $fqdn,
                    'port' => self::PROXMOX_PORT,
                    'should_verify_tls' => true,
                    'tls_ca' => $trust,
                    'token_id' => $token['id'],
                    'token_secret' => $token['secret'],
                ]));

                if ($result->success) {
                    return ['fqdn' => $fqdn, 'ca' => $trust, 'error' => null, 'message' => null];
                }

                $first ??= [
                    'fqdn' => $fqdn,
                    'ca' => $ca,
                    'error' => $result->errorCode,
                    'message' => $result->errorMessage,
                ];

                // Only a certificate failure is worth retrying with the CA.
                if ($result->errorCode !== ConnectionErrorCode::TLS_ERROR) {
                    break;
                }
            }
        }

        return $first;
    }
}
