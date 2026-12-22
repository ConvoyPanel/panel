import { BridgeKind, NodeBridge } from '@/types/network-interface.ts'
import { type MessageDescriptor, i18n } from '@lingui/core'
import { msg, t } from '@lingui/core/macro'

export const bridgeKindLabel: Record<BridgeKind, MessageDescriptor> = {
    linux: msg`Linux bridge`,
    ovs: msg`OVS bridge`,
    sdn: msg`SDN vnet`,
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
        i18n._(bridgeKindLabel[bridge.kind]),
        bridge.cidr ?? bridge.cidr6,
        bridge.isVlanAware &&
            (restricted ? t`VLAN-aware (${restricted})` : t`VLAN-aware`),
        !bridge.isActive && t`Inactive`,
        bridge.comment,
    ]
        .filter(Boolean)
        .join(' · ')
}
