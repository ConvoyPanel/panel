import { ImageIcon } from '@/types/image'
import { Node } from '@/types/node'
import { PaginatedResult } from '@/utils/http.ts'

/**
 * Where Convoy has a server in its provisioning lifecycle.
 *
 * A runtime mirror of `App.Enums.Server.ServerLifecycle`, which the generator emits as a
 * type-only union — this exists so the value can be used in label maps and comparisons.
 *
 * Suspension is deliberately absent: it is an independent axis carried by `suspendedAt`,
 * and a suspended server still reports whatever lifecycle it was in.
 */
export enum ServerLifecycle {
    Ready = 'ready',
    DeferredOsSelection = 'deferred_os_selection',
    Installing = 'installing',
    InstallFailed = 'install_failed',
    RestoringBackup = 'restoring_backup',
    Migrating = 'migrating',
    MigrationFailed = 'migration_failed',
    Deleting = 'deleting',
    DeletionFailed = 'deletion_failed',
}

export interface ServerOwner {
    id: number
    name: string
    email: string
    avatarUrl: string | null
}

/** The image a server was last installed from (`ServerImageData`). */
export interface ServerImage {
    uuid: string
    name: string
    icon: ImageIcon | null
    /** Its guest's password belongs to Administrator and follows Windows' rules. */
    isWindows: boolean
}

export type ConnectAddress = App.Data.Server.ConnectAddressData

export interface Server {
    id: number
    /** Whether the signed-in account owns this server, rather than having had it shared with them. */
    isOwner: boolean
    /**
     * What the signed-in account may do on this server. The owner and an operator get the whole
     * catalog, so the nav has one shape to read instead of an ownership special case.
     */
    permissions: App.Enums.Server.ServerPermission[]
    uuid: string
    uuidShort: string
    /** The id an integration knows this server by. Null for non-admin viewers, not just unset. */
    externalId: string | null
    /** What policies can cover it by. Always empty for non-admin viewers. */
    tags: string[]
    userId: number
    nodeId: number
    networkInterfaceId: number | null
    node?: Node
    /** Who the server belongs to. Sent to staff by admin endpoints that load it, the server list among them. */
    owner?: ServerOwner
    /**
     * The image it was last installed from, on the server lists. Null when nothing is on
     * record; absent where the endpoint did not load it.
     */
    /** What a search found it by, when that isn't its name. */
    match: App.Data.Server.ServerMatchData | null
    image?: ServerImage | null
    vmid: number
    hostname: string
    /** Where people reach it, or null without an address. */
    address: string | null
    /** Every address and port forward, `address` first. Staff only. */
    addresses: ConnectAddress[]
    name: string
    description: string | null
    /** Convoy's provisioning stage. Says nothing about suspension or power. */
    lifecycle: ServerLifecycle
    /** ISO timestamp of an administrative suspension, or null if not suspended. */
    suspendedAt: string | null
    /** What its owner was told about why. Null for anyone it is shared with. */
    suspensionReason: string | null
    /** The admin who did it. Null for an integration, absent outside an admin's view of one server. */
    suspendedBy?: string | null
    /**
     * When this server was flagged for an operator, why, and the values its wording
     * needs (see `features/servers/flag-copy.ts`). All null for non-admin viewers, not
     * just unflagged servers.
     */
    flaggedAt: string | null
    flagReason: App.Enums.Server.ServerFlagReason | null
    flagProperties: Record<string, unknown> | null
    /** Whether the server's node failed its last check, so nothing live can be read or done. */
    isNodeUnreachable: boolean
    /** The node answers, but the server's VM isn't on it. */
    isGuestMissing: boolean
    /** The VM at the server's VMID may be another one's, so nothing is read from it or sent to it. */
    isGuestUnrecognized: boolean
    /** Its VM still has the network of the node it was moved from, so it can't be started. */
    isNetworkPending: boolean
    /** Its last migration got the VM to another node, but not the server. */
    isSwitchPending: boolean
    /** The node it goes to when its turn comes. Null for non-admin viewers too. */
    waitsToMoveTo: string | null
    /** Where Convoy found its VM when its own node doesn't have it. Only on an admin's view of one server. */
    guestLocation: App.Data.Server.GuestLocationData | null
    /** The guest's live power state per the last poll, or null for "we cannot say". */
    powerState: App.Enums.Server.PowerState | null
    cpu: number
    memory: number
    /** The system disk. */
    disk: number
    /** Every disk, the system disk first. Empty on a list of servers. */
    diskSizes: number[]
    backup: {
        countLimit: number
        sizeLimit: number
        /** False when the node has nowhere to put a backup, so none can run. */
        hasStorage: boolean
    }
    bandwidth: {
        usage: number
        limit: number
        /** The day of the month (1–31) the quota starts over. */
        resetDay: number
        /** When it does so next, as an ISO timestamp. */
        resetsAt: string
        speedLimit: number | null
        /** The server's own setting for when it is used up. Null follows its node. */
        overagePenalty: App.Data.Server.OveragePenaltyData | null
        /** What really happens then, from the server, its node or the panel. */
        effectivePenalty: App.Data.Server.OveragePenaltyData
    }
    /** What was changed while it ran and only counts after a restart. */
    pendingChanges: App.Data.Server.PendingChangeData[]
    vlanTag: number | null
    /** The addresses and ports moves replaced. Null once dismissed. */
    addressChange: App.Data.Server.ServerAddressChangeData | null
    createdAt: Date
}

export type PaginatedServers = PaginatedResult<Server>

/**
 * The subset of `PowerState` the live status endpoint reports — Proxmox only ever answers
 * running or stopped there; the synthetic transition states are Convoy's own.
 */
export type ObservedPowerState = 'running' | 'stopped'

export interface PendingPowerAction {
    command:
        | 'start'
        | 'restart'
        | 'shutdown'
        | 'kill'
        | 'reset'
        | 'resume'
        | 'suspend'
    requestedAt: string
    waitedSeconds: number
}

export interface PowerActionResult {
    command: PendingPowerAction['command']
    // Mirrors the pending action's requestedAt, so a result can be matched to
    // the specific action the UI was showing as in progress.
    requestedAt: string
    ok: boolean
    // Proxmox's raw task exit string on failure, for staff; "OK"/"WARNINGS" on success.
    exitStatus: string | null
    // Why it failed, for anyone.
    errorReason: string | null
    // The guest was asked to shut down and hadn't after five minutes.
    timedOut: boolean
}

export interface ServerStateData {
    powerState: ObservedPowerState
    cpuUsed: number
    memoryTotal: number
    memoryUsed: number
    uptime: number
    pendingPowerAction: PendingPowerAction | null
    lastPowerAction: PowerActionResult | null
    /** Bytes since the guest started; null when Proxmox left them out. */
    diskRead: number | null
    diskWrite: number | null
    netIn: number | null
    netOut: number | null
}

export interface ServerTimepointData {
    cpuUsed: number
    memoryUsed: number
    network: {
        in: number
        out: number
    }
    disk: {
        write: number
        read: number
    }
    timestamp: Date
}

export interface ServerResources {
    usedBytes: number
    totalBytes: number
}
