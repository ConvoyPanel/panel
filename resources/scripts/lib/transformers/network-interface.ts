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
    isAllowed: raw.isAllowed ?? true,
})

export const rawDataToNetworkInterface = (raw: any): NetworkInterface => ({
    id: raw.id,
    nodeId: raw.nodeId,
    name: raw.name,
    description: raw.description,
    isVlanAware: raw.isVlanAware,
    vlanTag: raw.vlanTag,
    allowedVlanTags: raw.allowedVlanTags ?? null,
    isManagedNat: raw.isManagedNat ?? false,
    isMissing: raw.isMissing ?? false,
    isIsolated: raw.isIsolated ?? false,
    isPlacementTarget: raw.isPlacementTarget ?? true,
    poolVlanTag: raw.poolVlanTag ?? null,
    portForwardStart: raw.portForwardStart ?? null,
    portForwardEnd: raw.portForwardEnd ?? null,
    portForwardLimit: raw.portForwardLimit ?? null,
    publicAddress: raw.publicAddress ?? null,
    serversCount: raw.serversCount ?? 0,
    addressPoolsCount: raw.addressPoolsCount ?? 0,
    poolServersCount: raw.poolServersCount ?? null,
    ipRanges: raw.ipRanges ?? [],
    vlans: (raw.vlans ?? []).map(rawDataToVlan),
    nodeAccess: raw.nodeAccess ?? null,
    node: raw.node ?? undefined,
})

export const rawDataToNodeBridge = (raw: any): NodeBridge => ({
    name: raw.name,
    kind: raw.kind,
    isVlanAware: raw.isVlanAware,
    allowedVlanTags: raw.allowedVlanTags ?? null,
    isActive: raw.isActive,
    cidr: raw.cidr ?? null,
    cidr6: raw.cidr6 ?? null,
    gateway: raw.gateway ?? null,
    comment: raw.comment ?? null,
})
