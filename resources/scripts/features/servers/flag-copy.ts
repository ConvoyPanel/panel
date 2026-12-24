import { listSeparator } from '@/utils/list.ts'
import { plural, t } from '@lingui/core/macro'

/**
 * The wording for every server flag.
 *
 * The backend stores only the reason key and a properties bag, so the sentence lives
 * here and can be reworded or translated without a migration, the same split as
 * `features/audit/event-copy.ts`. The map is typed against the generated
 * `ServerFlagReason` enum, so a reason added in PHP without wording here is a type error.
 */

type ServerFlagReason = App.Enums.Server.ServerFlagReason

export type FlagProperties = Record<string, unknown> | null

/** A property rendered as text, or a placeholder when the poll didn't record it. */
const text = (properties: FlagProperties, key: string): string => {
    const value = properties?.[key]

    return typeof value === 'string' || typeof value === 'number'
        ? String(value)
        : t`unknown`
}

const strings = (properties: FlagProperties, key: string): string[] => {
    const value = properties?.[key]

    return Array.isArray(value)
        ? value.filter((item): item is string => typeof item === 'string')
        : []
}

/** `a`, `a and b`, `a, b and c`. */
export const joinNames = (names: string[]): string => {
    if (names.length <= 1) return names[0] ?? t`unknown`

    const rest = names.slice(0, -1).join(listSeparator())
    const last = names[names.length - 1]

    return t`${rest} and ${last}`
}

const SERVER_FLAG_COPY: Record<
    ServerFlagReason,
    (properties: FlagProperties) => string
> = {
    duplicate_vmid: p => {
        const vmid = text(p, 'vmid')
        const node = text(p, 'node')

        return t`More than one server has VMID ${vmid}, so Convoy can't tell which one Proxmox moved to ${node}. Delete the server that no longer exists.`
    },
    unregistered_node: p => {
        const node = text(p, 'node')

        return t`Proxmox moved this server to ${node}, which isn't enrolled in Convoy. Enroll ${node}, or move the server back in Proxmox.`
    },
    identity_mismatch: p => {
        const vmid = text(p, 'vmid')
        const node = text(p, 'node')

        return t`Convoy doesn't recognize the VM with VMID ${vmid} on ${node} as this server's, so it won't start, stop, rebuild or delete it. If it's this server's VM and only its SMBIOS UUID was changed, confirm it. If it isn't, delete this server and keep the VM.`
    },
    missing_bridge: p => {
        const node = text(p, 'node')
        const bridge = text(p, 'bridge')

        return t`Proxmox moved this server to ${node}, which has no ${bridge} network interface in Convoy. Network changes are paused until you add it.`
    },
    unreachable_addresses: p => {
        const names = strings(p, 'pools')
        const count = names.length
        const pools = joinNames(names)
        const node = text(p, 'node')
        const bridge = text(p, 'bridge')

        return plural(count, {
            one: `Proxmox moved this server to ${node}, where ${bridge} doesn't carry the ${pools} IP pool. Network changes are paused until you attach it to ${bridge} or move the server back in Proxmox.`,
            other: `Proxmox moved this server to ${node}, where ${bridge} doesn't carry the ${pools} IP pools. Network changes are paused until you attach them to ${bridge} or move the server back in Proxmox.`,
        })
    },
    migration_source_unconfirmed: p => {
        const node = text(p, 'node')
        const vmid = text(p, 'vmid')

        if (p?.is_running === true) {
            return t`Convoy migrated this server, but its old copy, VMID ${vmid}, is running on ${node} with the same addresses. Stop and delete it there in Proxmox. The flag clears once Convoy sees it's gone.`
        }

        return t`Convoy migrated this server but couldn't confirm that ${node} deleted its old copy, VMID ${vmid}. If it's still on ${node}, delete it there in Proxmox. The flag clears once Convoy sees it's gone.`
    },
    restore_incomplete: () =>
        t`A backup was restored, but Convoy couldn't apply the server's plan, network and firewall settings afterwards. The VM has the backup's, so it can't be started. Apply the settings again once the node is healthy.`,
    guest_missing: p => {
        const vmid = text(p, 'vmid')
        const node = text(p, 'node')

        return t`VM ${vmid} is no longer on ${node}. Restore a backup, or delete the server if it isn't coming back. The flag clears by itself when the VM is on ${node} again.`
    },
}

export const describeServerFlag = (
    reason: ServerFlagReason,
    properties: FlagProperties
): string => SERVER_FLAG_COPY[reason](properties)

/**
 * Why a flagged server can't be migrated, or null when its flag doesn't stop
 * that. Matches what the API refuses.
 */
export const describeMigrationBlock = (
    reason: ServerFlagReason | null
): string | null =>
    reason !== null && reason !== 'migration_source_unconfirmed'
        ? t`Resolve the flag on this server first.`
        : null
