<?php

namespace App\Data\Node;

use App\Data\Node\Updates\AgentUpdateData;
use App\Data\Node\Updates\PveUpdateData;
use App\Data\Server\OveragePenaltyData;
use App\Data\Transformers\JsonObjectTransformer;
use App\Enums\Anchor\AnchorCompatibility;
use App\Enums\Anchor\PanelKeyStatus;
use App\Enums\Anchor\PanelTlsMode;
use App\Enums\Cluster\ClusterFlagReason;
use App\Enums\Node\ConnectionErrorCode;
use App\Enums\Node\NodeStatus;
use App\Models\Node;
use App\Services\Anchor\AnchorReleaseService;
use App\Services\Anchor\ClusterCaService;
use App\Services\Servers\OveragePenaltyResolver;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;
use Spatie\LaravelData\Optional;

#[MapInputName(SnakeCaseMapper::class)]
class NodeData extends Data
{
    public function __construct(
        public int $id,
        /** @var list<string> */
        public array $tags,
        public string $displayName,
        public string $name,
        /**
         * The display name of the PVE cluster this host belongs to, or null
         * when it is standalone (or not yet resolved).
         *
         * Discovered by the poll; a label only -- identity lives on the
         * cluster row's CA fingerprint. Standalone is a real answer, not a
         * gap: it is the one that explains why a node is offered nothing to
         * attach.
         */
        public ?string $clusterName,
        /** The cluster row's id, so the frontend can address cluster actions (unflag). */
        public ?int $clusterId,
        /**
         * When the identity tripwire flagged this node's cluster, why, and
         * the values the frontend words it with -- see ClusterIdentityService.
         * While it stands, storage adoption and server placement
         * reconciliation for the whole scope are on hold, so the operator has
         * to see it to confirm it.
         */
        public ?string $clusterFlaggedAt,
        public ?ClusterFlagReason $clusterFlagReason,
        /** @var array<string, mixed>|null */
        #[WithTransformer(JsonObjectTransformer::class)]
        public ?array $clusterFlagProperties,
        /**
         * Whether Proxmox enforces guest firewalls in this node's cluster (the
         * datacenter firewall is on). Null until Convoy has checked.
         */
        public ?bool $clusterFirewallEnforced,
        /** Set while an admin's request to turn the firewall on runs. */
        public ?string $clusterFirewallEnablingAt,
        /** Why the last request to turn the firewall on failed. */
        public ?string $clusterFirewallError,
        /** Whether this node's side of its cluster has quorum. Null outside a cluster, or before a check. */
        public ?bool $hasQuorum,
        public bool $shouldVerifyTls,
        /** SHA-256 of the cluster CA the panel trusts for this node, as Proxmox writes it. */
        public ?string $clusterCaFingerprint,
        /**
         * A new cluster CA the node's agent reported that the panel couldn't
         * verify, waiting for an admin to approve it, and since when.
         */
        public ?string $pendingClusterCaFingerprint,
        public ?string $pendingClusterCaAt,
        public string $fqdn,
        public int $socketCount,
        public int $coreCount,
        public int $cpuCount,
        public int $memory,
        public int $memoryOverallocate,
        public int $memoryAllocated,
        /** Percent over the node's threads the vCPUs handed out may reach; null is no limit. */
        public ?int $cpuOverallocate,
        public int $cpuAllocated,
        /** Off while the node is being drained: nothing new is created on it or moved to it. */
        public bool $isAcceptingServers,
        /**
         * Nameservers for servers built here whose pool sets none; null leaves the panel's.
         *
         * @var list<string>|null
         */
        public ?array $nameservers,
        public ?int $relayId,
        /**
         * The agent installed on this host, or null where none is. Every
         * Proxmox API call goes through it, so a node without one, such as one
         * carried over from v4, cannot be managed until one is installed.
         */
        public ?AnchorCompatibility $agentCompatibility,
        public ?string $agentVersion,
        /** The newer Anchor release this node can move to. Null when it runs the newest. */
        public ?AgentUpdateData $agentUpdate,
        public ?string $agentPublicUrl,
        public ?string $agentLastSeenAt,
        public ?string $agentEnrolledAt,
        /** @var array<int, string> */
        public array $agentCapabilities,
        /** Which of the panel's keys the agent has pinned. Null until it enrolls. */
        public ?PanelKeyStatus $agentPanelKeyStatus,
        /** How the agent's last connection to the panel was verified. Null until it reports it. */
        public ?PanelTlsMode $agentPanelTlsMode,
        /** What pins the panel's key on the node, when it has none or one the panel no longer holds. */
        public ?string $agentPanelKeyCommand,
        /** Proxmox VE on this host, such as `9.2.2`. Null until Convoy has checked. */
        public ?string $pveVersion,
        /** What there is to do about this host's Proxmox VE, kernel and QEMU. Null when nothing. */
        public ?PveUpdateData $pveUpdate,
        /** Left out inside other records, where it isn't counted. */
        public int|Optional $serversCount,
        /**
         * Reachability as of {@see $statusCheckedAt}, written by `nodes:poll`
         * and degraded to `unknown` once too stale to trust. Never read live
         * per request: see docs/node-status-plan.md.
         */
        public NodeStatus $status = NodeStatus::UNKNOWN,
        /** Why it is unreachable, in the connection test's vocabulary. */
        public ?ConnectionErrorCode $statusCode = null,
        /** The error behind {@see $statusCode} as it came, in English. */
        public ?string $statusMessage = null,
        /**
         * The IP address in use because the node's name doesn't resolve in the
         * panel. Only for one node, not in a list.
         */
        public ?string $addressInUse = null,
        /** Last *successful* contact, so the UI can say how stale this is. */
        public ?string $lastSeenAt = null,
        public ?string $statusCheckedAt = null,
        /**
         * This node's override of the quota-overage penalty. Null = inherit the
         * global tier, which is what {@see $defaultOveragePenalty} carries.
         */
        public ?OveragePenaltyData $overagePenalty = null,
        /**
         * The global-tier default this node falls back to when it has no
         * override. Sent so the settings UI can show the resolved *effective*
         * value while the field is left on "Inherit"; it is read-only here and
         * is edited on the global Settings screen.
         */
        public ?OveragePenaltyData $defaultOveragePenalty = null,
    ) {}

    public static function fromModel(Node $node): self
    {
        return new self(
            id: $node->id,
            tags: $node->tags ?? [],
            displayName: $node->display_name,
            name: $node->name,
            clusterName: $node->cluster?->name,
            clusterId: $node->cluster_id,
            clusterFlaggedAt: $node->cluster?->flagged_at?->toIso8601String(),
            clusterFlagReason: $node->cluster?->flag_reason,
            clusterFlagProperties: $node->cluster?->flag_properties,
            clusterFirewallEnforced: $node->cluster?->firewall_enforced,
            clusterFirewallEnablingAt: $node->cluster?->firewall_enabling_at?->toIso8601String(),
            clusterFirewallError: $node->cluster?->firewall_error,
            hasQuorum: $node->has_quorum,
            shouldVerifyTls: $node->should_verify_tls,
            clusterCaFingerprint: ClusterCaService::fingerprint($node->tls_ca),
            pendingClusterCaFingerprint: ClusterCaService::fingerprint($node->pending_tls_ca),
            pendingClusterCaAt: $node->pending_tls_ca_at?->toIso8601String(),
            fqdn: $node->fqdn,
            socketCount: $node->socket_count,
            coreCount: $node->core_count,
            cpuCount: $node->cpu_count,
            memory: (int) $node->memory,
            memoryOverallocate: $node->memory_overallocate,
            memoryAllocated: (int) ($node->memory_allocated ?? 0),
            cpuOverallocate: $node->cpu_overallocate,
            cpuAllocated: (int) ($node->cpu_allocated ?? 0),
            isAcceptingServers: $node->is_accepting_servers ?? true,
            nameservers: $node->nameservers ?: null,
            relayId: $node->relay_id,
            agentCompatibility: $node->hasAnchor() ? $node->anchorCompatibility() : null,
            agentVersion: $node->agent_version,
            agentUpdate: app(AnchorReleaseService::class)->updateFor($node->agent_version),
            agentPublicUrl: $node->agent_public_url,
            agentLastSeenAt: $node->agent_last_seen_at?->toIso8601String(),
            agentEnrolledAt: $node->agent_enrolled_at?->toIso8601String(),
            agentCapabilities: $node->agent_capabilities ?? [],
            agentPanelKeyStatus: $node->anchorPanelKeyStatus(),
            agentPanelTlsMode: $node->agent_panel_tls_mode,
            agentPanelKeyCommand: $node->anchorPanelKeyCommand(),
            pveVersion: $node->pve_version,
            pveUpdate: PveUpdateData::fromNode($node),
            serversCount: isset($node->servers_count) ? (int) $node->servers_count : Optional::create(),
            status: $node->currentStatus(),
            // Only meaningful alongside a live `unreachable`; a stale row keeps
            // its last code in the database, but sending it with an `unknown`
            // status would invite the UI to explain a failure it cannot vouch for.
            statusCode: $node->currentStatus() === NodeStatus::UNREACHABLE
                ? $node->status_code
                : null,
            statusMessage: $node->currentStatus() === NodeStatus::UNREACHABLE ? $node->status_message : null,
            lastSeenAt: $node->last_seen_at?->toIso8601String(),
            statusCheckedAt: $node->status_checked_at?->toIso8601String(),
            overagePenalty: $node->overage_penalty,
            defaultOveragePenalty: app(OveragePenaltyResolver::class)->global(),
        );
    }
}
