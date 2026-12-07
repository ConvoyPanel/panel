import {
    NetworkInterface,
    NodeBridge,
    Vlan,
} from '@/types/network-interface.ts'

export const rawDataToVlan = (raw: any): Vlan => ({
    id: raw.id ?? null,
    networkInterfaceId: raw.networkInterfaceId,
    tag: raw.tag,
    name: raw.name,
    description: raw.description,
    serversCount: raw.serversCount ?? 0,
})

export const rawDataToNetworkInterface = (raw: any): NetworkInterface => ({
    id: raw.id,
    nodeId: raw.nodeId,
    name: raw.name,
    description: raw.description,
    isVlanAware: raw.isVlanAware,
    vlanTag: raw.vlanTag,
    isManagedNat: raw.isManagedNat ?? false,
    portForwardStart: raw.portForwardStart ?? null,
    portForwardEnd: raw.portForwardEnd ?? null,
    portForwardLimit: raw.portForwardLimit ?? null,
    publicAddress: raw.publicAddress ?? null,
    serversCount: raw.serversCount ?? 0,
    addressPoolsCount: raw.addressPoolsCount ?? 0,
    vlans: (raw.vlans ?? []).map(rawDataToVlan),
    node: raw.node ?? undefined,
})

export const rawDataToNodeBridge = (raw: any): NodeBridge => ({
    name: raw.name,
    kind: raw.kind,
    isVlanAware: raw.isVlanAware,
    isActive: raw.isActive,
    cidr: raw.cidr ?? null,
    cidr6: raw.cidr6 ?? null,
    gateway: raw.gateway ?? null,
    comment: raw.comment ?? null,
})
