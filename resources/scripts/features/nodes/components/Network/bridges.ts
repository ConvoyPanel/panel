import { BridgeKind, NodeBridge } from '@/types/network-interface.ts'

export const bridgeKindLabel: Record<BridgeKind, string> = {
    linux: 'Linux bridge',
    ovs: 'OVS bridge',
    sdn: 'SDN vnet',
}

/** One line for a bridge in a picker: its kind, address and VLAN mode. */
export const bridgeSummary = (bridge: NodeBridge) =>
    [
        bridgeKindLabel[bridge.kind],
        bridge.cidr ?? bridge.cidr6,
        bridge.isVlanAware && 'VLAN-aware',
        !bridge.isActive && 'Inactive',
        bridge.comment,
    ]
        .filter(Boolean)
        .join(' · ')
