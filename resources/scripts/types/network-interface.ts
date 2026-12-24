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
    /**
     * The bridge lets this tag through: it's VLAN-aware in Proxmox and the tag
     * is in its allowed list.
     */
    isAllowed: boolean
}

export interface NetworkInterface {
    id: number
    nodeId: number
    name: string
    description: string | null
    isVlanAware: boolean
    vlanTag: number | null
    /** Tags the bridge lets through, as `2-4094` or `10,20,100-200`. Null when it isn't VLAN-aware. */
    allowedVlanTags: string | null
    /** Convoy created this bridge as an SDN NAT network. */
    isManagedNat: boolean
    /** A NAT network Proxmox no longer lists, so no server can use it. */
    isMissing: boolean
    /** Whether automatic placement may pick it. */
    isPlacementTarget: boolean
    /** On a NAT network Convoy made: its servers can't reach each other on it. */
    isIsolated: boolean
    /** Listed from a pool: the VLAN the pool is kept to here, or null for any. */
    poolVlanTag: number | null
    /** Listed from a pool: the servers here that hold an address of the pool. */
    poolServersCount: number | null
    /** Both null when port forwarding is off. */
    portForwardStart: number | null
    portForwardEnd: number | null
    /** Forwards per server; null for no cap. */
    portForwardLimit: number | null
    publicAddress: string | null
    serversCount: number
    addressPoolsCount: number
    /** The blocks of the pools attached to it, as CIDRs: IPv4 first, then IPv6. */
    ipRanges: string[]
    /**
     * Declared and in-use VLANs merged, tag-ascending. Empty on a bridge that
     * isn't VLAN-aware, unless Proxmox stopped reporting it as VLAN-aware
     * while servers were on its VLANs.
     */
    vlans: Vlan[]
    /** What its servers can reach on the node. Null outside the node's own list. */
    nodeAccess: NodeAccess | null
    node?: Node
}

export type NodeAccess = App.Data.Node.Network.NodeAccessData
export type NodeDnsClient = App.Data.Node.Network.NodeDnsClientData

export type BridgeKind = 'linux' | 'ovs' | 'sdn'

/** A bridge as the node's own network configuration reports it. */
export interface NodeBridge {
    name: string
    kind: BridgeKind
    isVlanAware: boolean
    /** Same form as `NetworkInterface.allowedVlanTags`. */
    allowedVlanTags: string | null
    isActive: boolean
    cidr: string | null
    cidr6: string | null
    gateway: string | null
    comment: string | null
}

export type PaginatedNetworkInterfaces = PaginatedResult<NetworkInterface>
