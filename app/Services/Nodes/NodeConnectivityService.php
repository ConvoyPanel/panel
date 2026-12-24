<?php

namespace App\Services\Nodes;

use App\Data\Node\Connectivity\ConnectivityRowData;
use App\Data\Node\Connectivity\NodeConnectivityData;
use App\Enums\Anchor\AnchorCompatibility;
use App\Enums\Node\ConnectivityPath;
use App\Enums\Node\ConnectivityState;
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

    public function __construct(
        private AnchorSessionService $sessions,
        private NodeReachability $reachability,
    ) {}

    public function describe(Node $node): NodeConnectivityData
    {
        $relay = $node->hasAnchor() ? $this->sessions->relayFor($node) : null;

        return new NodeConnectivityData(
            hasAgent: $node->hasAnchor(),
            rows: ConnectivityRowData::collect([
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

    private function agentToPanel(Node $node): ConnectivityRowData
    {
        if (! $node->hasAnchor()) {
            return $this->off(ConnectivityPath::AGENT_TO_PANEL);
        }

        $address = $node->anchorPanelUrl();
        $overridden = filled($node->agent_panel_url_override);
        $error = $node->anchorConfigError();
        $isRefused = $error !== null && $error['revision'] === $node->anchorSettingsRevision();
        $isSilent = $node->agent_last_heartbeat_at?->lt(now()->subMinutes(AnchorProtocol::STATUS_TTL_MINUTES)) === true;

        if ($isSilent) {
            return $this->silent($node, $address, $overridden, $isRefused ? $error['message'] : null);
        }

        [$state, $detail] = match ($node->anchorCompatibility()) {
            AnchorCompatibility::UNENROLLED => [ConnectivityState::WARNING, __('The agent hasn’t finished enrolling.')],
            AnchorCompatibility::OFFLINE => [
                ConnectivityState::FAILED,
                $node->agent_last_seen_at === null
                    ? __('The agent hasn’t checked in yet.')
                    : __('Last seen :time.', ['time' => $node->agent_last_seen_at->diffForHumans()]),
            ],
            AnchorCompatibility::INCOMPATIBLE => [
                ConnectivityState::WARNING,
                __('Anchor :version does not speak protocol :protocol. Update Anchor on the node.', ['version' => $node->agent_version, 'protocol' => AnchorProtocol::VERSION]),
            ],
            default => match (true) {
                $isRefused => [
                    ConnectivityState::FAILED,
                    $error['retrying'] ?? false
                        ? __('The agent couldn’t apply its settings and tries again every 15 minutes: :message', ['message' => $error['message']])
                        : __('The agent couldn’t apply its settings: :message', ['message' => $error['message']]),
                ],
                $node->anchorSettingsApplied() === false => [
                    ConnectivityState::WARNING,
                    __('The agent hasn’t picked up the latest settings yet.'),
                ],
                $node->anchorSettingsApplied() === null => [
                    ConnectivityState::OK,
                    __('This Anchor version can’t take settings from the panel. Update Anchor on the node to manage them here.'),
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
            canRetry: $isRefused,
        );
    }

    /**
     * The agent hasn't called for a while. The panel may well reach it, which
     * keeps the node online, so this row is the only place that says it.
     */
    private function silent(Node $node, string $address, bool $overridden, ?string $reason): ConnectivityRowData
    {
        // With the current settings applied, the address it called is this one, however a proxy
        // in front of the panel spells it.
        $isElsewhere = $node->anchorSettingsApplied() !== true
            && $node->agent_heartbeat_url !== null
            && $node->agent_heartbeat_url !== $address;
        $time = $node->agent_last_heartbeat_at?->diffForHumans();

        return new ConnectivityRowData(
            path: ConnectivityPath::AGENT_TO_PANEL,
            state: ConnectivityState::FAILED,
            address: $address,
            overridden: $overridden,
            detail: $isElsewhere
                ? __('This node still calls :address, and was last heard from :time. Run this on it:', ['address' => $node->agent_heartbeat_url, 'time' => $time])
                : __('The agent no longer reaches the panel at this address. It was last heard from :time.', ['time' => $time]),
            canRetry: $node->anchorCan(AnchorProtocol::CHECK_IN_CAPABILITY),
            reason: $reason,
            command: $isElsewhere ? $this->moveCommand($address) : null,
        );
    }

    /** Points Anchor at another address by hand. It takes the rest from the panel once it's there. */
    private function moveCommand(string $address): string
    {
        $script = 's|^panel_url = .*|panel_url = "'.addcslashes($address, '\\&|').'/"|';

        return 'sed -i '.escapeshellarg($script).' /etc/anchor/anchor.toml && systemctl restart anchor';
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
                detail: __('The node has no address.'),
            );
        }

        $failure = $this->probe($node, $address);

        // The TLS setting governs this hop now: the agent's own call to
        // Proxmox pins the node's certificate. An override is always verified.
        $unverified = ! $node->should_verify_tls && ! $overridden;
        $note = $failure === null && $unverified ? __('The certificate isn’t verified.') : null;

        // Reachable over plain loopback only: an agent that has not yet taken
        // the TLS settings is still on 127.0.0.1, which the panel cannot reach.
        if ($failure !== null && ! $overridden && ! $node->anchorCan(AnchorProtocol::TLS_CAPABILITY)) {
            $failure = $node->anchorCan(AnchorProtocol::REMOTE_CONFIG_CAPABILITY)
                ? __('The agent hasn’t started serving HTTPS on port :port yet.', ['port' => Node::AGENT_PORT])
                : __('This Anchor version only listens on the node itself. Update Anchor on the node, or set an agent address.');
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
                    ? __('Browsers don’t trust the Proxmox certificate. Choose a relay.')
                    : __('Browsers connect to the agent directly.'),
            );
        }

        $outdated = $node->agentTrustedCa() !== null
            && $node->anchorCan(AnchorProtocol::TLS_CAPABILITY)
            && ! $relay->anchorCan(AnchorProtocol::RELAY_CA_CAPABILITY);

        [$state, $detail] = match (true) {
            $outdated => [ConnectivityState::FAILED, __(':relay needs a newer Anchor to reach this node.', ['relay' => $relay->name])],
            default => match ($relay->anchorCompatibility()) {
                AnchorCompatibility::COMPATIBLE => $this->upgradesBlocked($relay)
                    ? [ConnectivityState::FAILED, __('The proxy in front of :address blocks WebSockets, so no console opens.', ['address' => $relay->anchorPublicUrl()])]
                    : [ConnectivityState::OK, null],
                AnchorCompatibility::OFFLINE => [ConnectivityState::FAILED, __(':relay is offline.', ['relay' => $relay->name])],
                AnchorCompatibility::INCOMPATIBLE => [ConnectivityState::FAILED, __(':relay needs a newer Anchor.', ['relay' => $relay->name])],
                AnchorCompatibility::UNENROLLED => [ConnectivityState::WARNING, __(':relay has not enrolled yet.', ['relay' => $relay->name])],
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

    /**
     * Whether a proxy drops the WebSocket upgrade on its way to the relay, whose heartbeats don't
     * go through that proxy. The relay answers 401 to an upgrade without a session token, and 400
     * when the request that arrives isn't an upgrade. The panel may not reach its own public
     * address, so any other outcome says nothing.
     */
    private function upgradesBlocked(Relay $relay): bool
    {
        $address = $relay->anchorPublicUrl();

        if ($address === null) {
            return false;
        }

        try {
            return Http::withoutVerifying()
                ->timeout(self::PROBE_TIMEOUT_SECONDS)
                ->connectTimeout(2)
                ->withHeaders([
                    'Connection' => 'Upgrade',
                    'Upgrade' => 'websocket',
                    'Sec-WebSocket-Version' => '13',
                    'Sec-WebSocket-Key' => base64_encode(random_bytes(16)),
                ])
                ->get(rtrim($address, '/').'/api/v1/console')
                ->status() === 400;
        } catch (Throwable) {
            return false;
        }
    }

    /** Null when the agent answered as itself, else why not. */
    private function probe(Node $node, string $address): ?string
    {
        try {
            $response = $this->reachability->probe(
                fn () => $node->anchorHttp()
                    ->timeout(self::PROBE_TIMEOUT_SECONDS)
                    ->connectTimeout(self::PROBE_TIMEOUT_SECONDS)
                    ->get(rtrim($address, '/').'/api/v1/info'),
            );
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
            return __('The agent address returned HTTP :status.', ['status' => $response->status()]);
        }

        if ($response->json('mode') !== 'agent') {
            return __('There’s no Anchor agent at this address.');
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
