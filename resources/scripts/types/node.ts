import { PaginatedResult } from '@/utils/http.ts'

export interface Node {
    id: number
    tags: string[]
    displayName: string
    name: string
    shouldVerifyTls: boolean
    /** SHA-256 of the cluster CA the panel trusts for this node, as Proxmox writes it. */
    clusterCaFingerprint: string | null
    /** A new cluster CA the panel couldn't verify, held until an admin approves it. */
    pendingClusterCaFingerprint: string | null
    pendingClusterCaAt: string | null
    fqdn: string
    socketCount: number
    coreCount: number
    cpuCount: number
    memory: number
    memoryOverallocate: number
    memoryAllocated: number
    /** Percent over `cpuCount` the vCPUs handed out may reach. Null is no limit. */
    cpuOverallocate: number | null
    cpuAllocated: number
    /** Off while the node is being drained: no new server is created on it or moved to it. */
    isAcceptingServers: boolean
    /** For servers built here whose pool sets none. Null leaves the node's own resolvers. */
    nameservers: string[] | null
    /** The relay console sessions to this node go through, if any. */
    relayId: number | null
    /** Anchor on the node, which carries every Proxmox API call. Null without one. */
    agentVersion: string | null
    /** The newer Anchor release the node can move to. Null when it runs the newest. */
    agentUpdate: App.Data.Node.Updates.AgentUpdateData | null
    /** Proxmox VE on the node. Null until the panel has checked. */
    pveVersion: string | null
    /** The newer Proxmox VE, kernel or QEMU the node's own repositories offer. */
    pveUpdate: App.Data.Node.Updates.PveUpdateData | null
    /** Where the panel reaches the agent instead of the node's address on port 2115, if set. */
    agentPublicUrl: string | null
    agentEnrolledAt: string | null
    agentCapabilities: string[]
    /** Which of the panel's keys the agent has pinned. Null until it enrolls. */
    agentPanelKeyStatus: App.Enums.Anchor.PanelKeyStatus | null
    /** How the agent's last connection to the panel was verified. */
    agentPanelTlsMode: App.Enums.Anchor.PanelTlsMode | null
    /** Pins the panel's key on the node, when it has none or a retired one. */
    agentPanelKeyCommand: string | null
    serversCount: number
    /**
     * Reachability as of `statusCheckedAt`, written by the `nodes:poll`
     * scheduler rather than read live — see docs/node-status-plan.md. Already
     * degraded to `unknown` server-side when the last check is too stale to
     * stand behind, so this can be rendered as-is.
     */
    /**
     * The PVE cluster this host is in, or null when standalone. Standalone hosts
     * share no storage, which is why they are offered none to attach.
     */
    clusterName: string | null
    clusterId: number | null
    /**
     * When the cluster identity tripwire flagged this node's scope, why, and the
     * values its wording needs (see `features/nodes/cluster-flag-copy.ts`). While it
     * stands, storage adoption and server placement reconciliation for the whole
     * cluster are on hold.
     */
    clusterFlaggedAt: string | null
    clusterFlagReason: App.Enums.Cluster.ClusterFlagReason | null
    clusterFlagProperties: Record<string, unknown> | null
    /**
     * Whether Proxmox enforces guest firewalls in this node's cluster: the
     * datacenter firewall is on. Null until the panel has checked.
     */
    clusterFirewallEnforced: boolean | null
    /** Set while an admin's request to turn the firewall on runs. */
    clusterFirewallEnablingAt: string | null
    /** Why the last request to turn the firewall on failed. */
    clusterFirewallError: string | null
    /** Whether this node's side of its cluster has quorum. Null outside a cluster. */
    hasQuorum: boolean | null
    status: App.Enums.Node.NodeStatus
    /** Why it is unreachable. Only sent alongside an `unreachable` status. */
    statusCode: App.Enums.Node.ConnectionErrorCode | null
    /** The error behind `statusCode` as it came, in English. */
    statusMessage: string | null
    /** The IP address in use because the node's name doesn't resolve in the panel. */
    addressInUse: string | null
    /** ISO-8601. Last *successful* contact, so the UI can say how stale this is. */
    lastSeenAt: string | null
    statusCheckedAt: string | null
    /** This node's override of the quota-overage penalty; null = inherit global. */
    overagePenalty: App.Data.Server.OveragePenaltyData | null
    /** Read-only global-tier fallback, for showing the effective value. */
    defaultOveragePenalty: App.Data.Server.OveragePenaltyData | null
}

export type PaginatedNodes = PaginatedResult<Node>

export enum ConnectionErrorType {
    TlsError = 'TLS_ERROR',
    CertificateExpired = 'CERTIFICATE_EXPIRED',
    ConnectionRefused = 'CONNECTION_REFUSED',
    NoIpv6 = 'NO_IPV6',
    Timeout = 'TIMEOUT',
    DnsError = 'DNS_ERROR',
    TokenInvalid = 'INVALID_TOKEN',
    AnchorTokenRejected = 'ANCHOR_TOKEN_REJECTED',
    TokenMissingPermissions = 'TOKEN_MISSING_PERMISSIONS',
    AgentUnavailable = 'AGENT_UNAVAILABLE',
    ClockSkew = 'CLOCK_SKEW',
    ProxmoxUnreachable = 'PROXMOX_UNREACHABLE',
    Other = 'OTHER',
}

export interface ConnectionResult {
    success: boolean
    errorMessage: string | null
    errorCode: ConnectionErrorType | null
    data: NodeStatus | null
}

export interface NodeStatus {
    kernel: {
        build: string
        release: string
        os: string
        architecture: string
    }
    cpu: {
        socketCount: number
        coreCount: number
        cpuCount: number
        model: string
        flags: string
    }
    cpuUsage: number
    loadAverage: [number, number, number]
    memory: {
        used: number
        free: number
        total: number
        available: number | null
    }
    swap: {
        used: number
        free: number
        total: number
        available: number | null
    }
    rootFilesystem: {
        used: number
        free: number
        available: number
        total: number
    }
    boot: {
        mode: 'efi' | 'legacy-bios'
        secureBoot: boolean | null
    }
    pveVersion: string
    uptimeSeconds: number
}
