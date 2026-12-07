import { Node } from '@/types/node.ts'
import { PaginatedResult } from '@/utils/http.ts'

export interface Vlan {
    /**
     * Null for a VLAN that is in use but never declared — a server carries the
     * tag, but nothing describes it. It can't be renamed or deleted until it
     * is declared.
     */
    id: number | null
    networkInterfaceId: number
    tag: number
    name: string | null
    description: string | null
    serversCount: number
}

export interface NetworkInterface {
    id: number
    nodeId: number
    name: string
    description: string | null
    isVlanAware: boolean
    vlanTag: number | null
    /** Convoy created this bridge as an SDN NAT network. */
    isManagedNat: boolean
    /** Both null when port forwarding is off. */
    portForwardStart: number | null
    portForwardEnd: number | null
    /** Forwards per server; null for no cap. */
    portForwardLimit: number | null
    publicAddress: string | null
    serversCount: number
    addressPoolsCount: number
    /** Declared and in-use VLANs merged, tag-ascending. Empty on a non-trunk. */
    vlans: Vlan[]
    node?: Node
}

export type BridgeKind = 'linux' | 'ovs' | 'sdn'

/** A bridge as the node's own network configuration reports it. */
export interface NodeBridge {
    name: string
    kind: BridgeKind
    isVlanAware: boolean
    isActive: boolean
    cidr: string | null
    cidr6: string | null
    gateway: string | null
    comment: string | null
}

export type PaginatedNetworkInterfaces = PaginatedResult<NetworkInterface>
