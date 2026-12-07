<?php

namespace App\Services\Nodes;

use App\Data\Node\Connectivity\ConnectivityRowData;
use App\Data\Node\Connectivity\NodeConnectivityData;
use App\Enums\Anchor\AnchorCompatibility;
use App\Enums\Node\ConnectivityPath;
use App\Enums\Node\ConnectivityState;
use App\Enums\Node\NodeStatus;
use App\Exceptions\Proxmox\AgentUnavailableException;
use App\Models\Node;
use App\Models\Relay;
use App\Services\Anchor\AnchorSessionService;
use App\Support\Anchor\AnchorProtocol;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\LaravelData\DataCollection;
use Throwable;

/**
 * Describes each connection path for one node, so a broken one can be found
 * by looking rather than by working out which of several URLs governs it.
 *
 * Everything comes from what the pollers and heartbeats already recorded,
 * except the panel-to-agent row, which is checked live: nothing else records
 * whether the panel can reach the agent, and a stored guess is exactly what
 * this card exists to replace.
 */
class NodeConnectivityService
{
    private const PROBE_TIMEOUT_SECONDS = 5;

    /** Where the agent sends the panel's Proxmox calls, on the node itself. */
    private const LOCAL_PROXMOX_API = '127.0.0.1:8006';

    public function __construct(private AnchorSessionService $sessions) {}

    public function describe(Node $node): NodeConnectivityData
    {
        $relay = $node->hasAnchor() ? $this->sessions->relayFor($node) : null;

        return new NodeConnectivityData(
            hasAgent: $node->hasAnchor(),
            rows: ConnectivityRowData::collect([
                $this->proxmox($node),
                $this->agentToPanel($node),
                $this->panelToAgent($node),
                $this->console($node, $relay),
            ], DataCollection::class)->withoutWrapping(),
            relayId: $relay?->id,
            relayName: $relay?->name,
            relayIsDefault: $relay !== null && $node->relay_id === null,
            agentUrlOverride: $node->agent_public_url,
            panelUrlOverride: $node->agent_panel_url_override,
        );
    }

    /**
     * The agent calling the node's own Proxmox API, which every one of the
     * panel's Proxmox calls goes through. Its state is the status poll's,
     * which makes exactly such a call.
     */
    private function proxmox(Node $node): ConnectivityRowData
    {
        $state = match (true) {
            ! $node->proxiesProxmox() => ConnectivityState::FAILED,
            default => match ($node->currentStatus()) {
                NodeStatus::ONLINE => ConnectivityState::OK,
                NodeStatus::UNREACHABLE => ConnectivityState::FAILED,
                default => ConnectivityState::UNKNOWN,
            },
        };

        $detail = match (true) {
            ! $node->proxiesProxmox() => AgentUnavailableException::for($node)->getMessage(),
            $state === ConnectivityState::FAILED => $node->status_message,
            default => null,
        };

        return new ConnectivityRowData(
            path: ConnectivityPath::PROXMOX,
            state: $state,
            address: self::LOCAL_PROXMOX_API,
            overridden: false,
            detail: $detail,
        );
    }

    private function agentToPanel(Node $node): ConnectivityRowData
    {
        if (! $node->hasAnchor()) {
            return $this->off(ConnectivityPath::AGENT_TO_PANEL);
        }

        $address = $node->anchorPanelUrl();
        $overridden = filled($node->agent_panel_url_override);
        $error = $node->anchorConfigError();

        [$state, $detail] = match ($node->anchorCompatibility()) {
            AnchorCompatibility::UNENROLLED => [ConnectivityState::WARNING, 'The agent hasn’t finished enrolling.'],
            AnchorCompatibility::OFFLINE => [
                ConnectivityState::FAILED,
                $node->agent_last_seen_at === null
                    ? 'The agent hasn’t checked in yet.'
                    : 'Last seen '.$node->agent_last_seen_at->diffForHumans().'.',
            ],
            AnchorCompatibility::INCOMPATIBLE => [
                ConnectivityState::WARNING,
                "Anchor {$node->agent_version} does not speak protocol ".AnchorProtocol::VERSION.'. Update Anchor on the node.',
            ],
            default => match (true) {
                $error !== null && $error['revision'] === $node->anchorSettingsRevision() => [
                    ConnectivityState::FAILED,
                    "The agent couldn’t apply its settings: {$error['message']}",
                ],
                $node->anchorSettingsApplied() === false => [
                    ConnectivityState::WARNING,
                    'The agent hasn’t picked up the latest settings yet.',
                ],
                $node->anchorSettingsApplied() === null => [
                    ConnectivityState::OK,
                    'This Anchor version can’t take settings from the panel. Update Anchor on the node to manage them here.',
                ],
                default => [ConnectivityState::OK, null],
            },
        };

        return new ConnectivityRowData(
            path: ConnectivityPath::AGENT_TO_PANEL,
            state: $state,
            address: $address,
            overridden: $overridden,
            detail: $detail,
        );
    }

    private function panelToAgent(Node $node): ConnectivityRowData
    {
        if (! $node->hasAnchor()) {
            return $this->off(ConnectivityPath::PANEL_TO_AGENT);
        }

        $address = $node->anchorPublicUrl();
        $overridden = ! $node->agentUrlIsDerived();

        if ($address === null) {
            return new ConnectivityRowData(
                path: ConnectivityPath::PANEL_TO_AGENT,
                state: ConnectivityState::FAILED,
                address: null,
                overridden: false,
                detail: 'The node has no address.',
            );
        }

        $failure = $this->probe($node, $address);

        // The TLS setting governs this hop now: the agent's own call to
        // Proxmox pins the node's certificate. An override is always verified.
        $unverified = ! $node->should_verify_tls && ! $overridden;
        $note = $failure === null && $unverified ? 'The certificate isn’t verified.' : null;

        // Reachable over plain loopback only: an agent that has not yet taken
        // the TLS settings is still on 127.0.0.1, which the panel cannot reach.
        if ($failure !== null && ! $overridden && ! $node->anchorCan(AnchorProtocol::TLS_CAPABILITY)) {
            $failure = $node->anchorCan(AnchorProtocol::REMOTE_CONFIG_CAPABILITY)
                ? 'The agent hasn’t started serving HTTPS on port '.Node::AGENT_PORT.' yet.'
                : 'This Anchor version only listens on the node itself. Update Anchor on the node, or set an agent address.';
        }

        return new ConnectivityRowData(
            path: ConnectivityPath::PANEL_TO_AGENT,
            state: $failure === null ? ConnectivityState::OK : ConnectivityState::FAILED,
            address: $address,
            overridden: $overridden,
            detail: $failure ?? $note,
            unverified: $unverified,
        );
    }

    private function console(Node $node, ?Relay $relay): ConnectivityRowData
    {
        if (! $node->hasAnchor()) {
            return $this->off(ConnectivityPath::CONSOLE);
        }

        if ($relay === null) {
            // At its own address the agent serves the Proxmox certificate,
            // which no browser trusts.
            return new ConnectivityRowData(
                path: ConnectivityPath::CONSOLE,
                state: $node->agentUrlIsDerived() ? ConnectivityState::FAILED : ConnectivityState::OK,
                address: $node->anchorPublicUrl(),
                overridden: false,
                detail: $node->agentUrlIsDerived()
                    ? 'Browsers don’t trust the Proxmox certificate. Choose a relay.'
                    : 'Browsers connect to the agent directly.',
            );
        }

        $outdated = $node->agentTrustedCa() !== null
            && $node->anchorCan(AnchorProtocol::TLS_CAPABILITY)
            && ! $relay->anchorCan(AnchorProtocol::RELAY_CA_CAPABILITY);

        [$state, $detail] = match (true) {
            $outdated => [ConnectivityState::FAILED, "{$relay->name} needs a newer Anchor to reach this node."],
            default => match ($relay->anchorCompatibility()) {
                AnchorCompatibility::COMPATIBLE => [ConnectivityState::OK, null],
                AnchorCompatibility::OFFLINE => [ConnectivityState::FAILED, "{$relay->name} is offline."],
                AnchorCompatibility::INCOMPATIBLE => [ConnectivityState::FAILED, "{$relay->name} needs a newer Anchor."],
                AnchorCompatibility::UNENROLLED => [ConnectivityState::WARNING, "{$relay->name} has not enrolled yet."],
            },
        };

        return new ConnectivityRowData(
            path: ConnectivityPath::CONSOLE,
            state: $state,
            address: $relay->anchorPublicUrl(),
            overridden: $node->relay_id !== null,
            detail: $detail,
        );
    }

    /** Null when the agent answered as itself, else why not. */
    private function probe(Node $node, string $address): ?string
    {
        try {
            $response = Http::withOptions($node->anchorHttpOptions())
                ->timeout(self::PROBE_TIMEOUT_SECONDS)
                ->connectTimeout(self::PROBE_TIMEOUT_SECONDS)
                ->get(rtrim($address, '/').'/api/v1/info');
        } catch (Throwable $exception) {
            // cURL's own sentence names the cause (refused, timed out,
            // certificate), and the prefix around it adds nothing.
            return Str::of($exception->getMessage())
                ->after('cURL error ')
                ->before(' (see ')
                ->replaceMatches('/^\d+:\s*/', '')
                ->limit(200)
                ->toString();
        }

        if (! $response->successful()) {
            return "The agent address returned HTTP {$response->status()}.";
        }

        if ($response->json('mode') !== 'agent') {
            return 'There’s no Anchor agent at this address.';
        }

        return null;
    }

    private function off(ConnectivityPath $path): ConnectivityRowData
    {
        return new ConnectivityRowData(
            path: $path,
            state: ConnectivityState::OFF,
            address: null,
            overridden: false,
            detail: null,
        );
    }
}
