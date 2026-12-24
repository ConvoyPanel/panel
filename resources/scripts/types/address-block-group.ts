import { AddressCapacity } from '@/types/address-capacity.ts'
import { PaginatedResult } from '@/utils/http.ts'

export interface AddressBlockGroup {
    id: number
    name: string
    description: string | null
    addressBlocksCount: number
    nodesCount: number
    capacity: AddressCapacity
    /**
     * The NAT network this pool was made for. Such a pool stays attached to
     * that network alone, and its blocks' ranges can't change.
     */
    natNetwork: NatNetworkRef | null
    /** The networks of its blocks, as CIDRs: IPv4 first, then IPv6. */
    ipRanges: string[]
    /** For servers whose first address comes from this pool. Null leaves it to the node. */
    nameservers: string[] | null
}

export interface NatNetworkRef {
    /** The network interface's id. */
    id: number
    name: string
    nodeId: number
    nodeName: string
}

export type PaginatedAddressBlockGroups = PaginatedResult<AddressBlockGroup>
