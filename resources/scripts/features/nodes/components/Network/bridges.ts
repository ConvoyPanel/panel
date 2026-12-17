import { BridgeKind, NodeBridge } from '@/types/network-interface.ts'

export const bridgeKindLabel: Record<BridgeKind, string> = {
    linux: 'Linux bridge',
    ovs: 'OVS bridge',
    sdn: 'SDN vnet',
}

/** What Proxmox lets through a VLAN-aware bridge that sets no list of its own. */
export const DEFAULT_VLAN_TAGS = '2-4094'

/** `10,20,100-200` as `10, 20, 100–200`. */
export const formatVlanTags = (tags: string) =>
    tags.split(',').join(', ').replace(/-/g, '–')

/** A bridge's allowed tags, when they're narrower than Proxmox's default. */
export const restrictedVlanTags = (tags: string | null) =>
    tags !== null && tags !== DEFAULT_VLAN_TAGS ? formatVlanTags(tags) : null

/** One line for a bridge in a picker: its kind, address and VLAN mode. */
export const bridgeSummary = (bridge: NodeBridge) => {
    const restricted = restrictedVlanTags(bridge.allowedVlanTags)

    return [
        bridgeKindLabel[bridge.kind],
        bridge.cidr ?? bridge.cidr6,
        bridge.isVlanAware &&
            (restricted ? `VLAN-aware (${restricted})` : 'VLAN-aware'),
        !bridge.isActive && 'Inactive',
        bridge.comment,
    ]
        .filter(Boolean)
        .join(' · ')
}
