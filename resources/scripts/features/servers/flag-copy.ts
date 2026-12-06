import { VERDICT_LABELS } from '@/features/adoption/api.ts'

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
        : 'unknown'
}

const strings = (properties: FlagProperties, key: string): string[] => {
    const value = properties?.[key]

    return Array.isArray(value)
        ? value.filter((item): item is string => typeof item === 'string')
        : []
}

/** `a`, `a and b`, `a, b and c`. */
export const joinNames = (names: string[]): string =>
    names.length <= 1
        ? (names[0] ?? 'unknown')
        : `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`

/** `the Public IP pool`, `the Public and Private IP pools`. */
const ipPools = (names: string[]): string =>
    names.length === 1
        ? `the ${names[0]} IP pool`
        : `the ${joinNames(names)} IP pools`

const unclaimedAddresses = (properties: FlagProperties): string | null => {
    const addresses = Array.isArray(properties?.addresses)
        ? (properties.addresses as { ip?: unknown; verdict?: unknown }[])
        : []

    const listed = addresses
        .filter(address => typeof address.ip === 'string')
        .map(address => {
            const label =
                VERDICT_LABELS[address.verdict as keyof typeof VERDICT_LABELS]

            return label
                ? `${address.ip} (${label.toLowerCase()})`
                : String(address.ip)
        })

    return listed.length > 0 ? joinNames(listed) : null
}

const SERVER_FLAG_COPY: Record<
    ServerFlagReason,
    (properties: FlagProperties) => string
> = {
    duplicate_vmid: p =>
        `More than one server has VMID ${text(p, 'vmid')}, so Convoy can't tell which one Proxmox moved to ${text(p, 'node')}. Delete the server that no longer exists.`,
    unregistered_node: p =>
        `Proxmox moved this server to ${text(p, 'node')}, which isn't enrolled in Convoy. Enroll ${text(p, 'node')}, or move the server back in Proxmox.`,
    identity_mismatch: p =>
        `The VM with VMID ${text(p, 'vmid')} on ${text(p, 'node')} has a different SMBIOS UUID, so Convoy won't treat it as this server. If it's the same VM, restore its SMBIOS UUID in Proxmox.`,
    missing_bridge: p =>
        `Proxmox moved this server to ${text(p, 'node')}, which has no ${text(p, 'bridge')} network interface in Convoy. Network changes are paused until you add it.`,
    unreachable_addresses: p => {
        const pools = strings(p, 'pools')

        return `Proxmox moved this server to ${text(p, 'node')}, where ${text(p, 'bridge')} doesn't carry ${ipPools(pools)}. Network changes are paused until you attach ${pools.length === 1 ? 'it' : 'them'} to ${text(p, 'bridge')} or move the server back in Proxmox.`
    },
    unclaimed_addresses: p => {
        const addresses = unclaimedAddresses(p)

        return addresses
            ? `Convoy couldn't take over ${addresses} when this server was adopted. Assign the addresses to this server, or clear the flag to leave them unmanaged.`
            : "Convoy couldn't take over some of this server's addresses when it was adopted. Assign them to this server, or clear the flag to leave them unmanaged."
    },
}

export const describeServerFlag = (
    reason: ServerFlagReason,
    properties: FlagProperties
): string => SERVER_FLAG_COPY[reason](properties)

/**
 * Whether an operator can clear this flag. Placement flags clear themselves once the
 * problem is fixed, and the API refuses to clear them by hand.
 */
export const isClearableFlag = (reason: ServerFlagReason): boolean =>
    reason === 'unclaimed_addresses'
