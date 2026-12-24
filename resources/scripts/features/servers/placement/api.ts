import { serverQueries } from '@/features/servers/admin/api.ts'
import ServerPlacementController from '@/wayfinder/actions/App/Http/Controllers/Admin/ServerPlacementController'
import { keepPreviousData, queryOptions } from '@tanstack/react-query'

import { type DataResponse, apiFetch } from '@/lib/api'

/** A bridge of a node, or one of its VLANs, a new server can go on. */
export interface ServerNetwork {
    networkInterfaceId: number
    networkInterfaceName: string
    /** What the server is given as its own tag. Null is the bridge's own network. */
    vlanTag: number | null
    /** The VLAN it ends up on. Null is untagged. */
    effectiveVlanTag: number | null
    vlanName: string | null
    freeIpv4Count: number
    /** Null when there are too many to count. */
    freeIpv6Count: number | null
    /** Whether it has the addresses the server needs. */
    hasEnough: boolean
}

export type PlacementProblem =
    | 'no_storage'
    | 'no_network'
    | 'no_addresses'
    | 'network_not_chosen'

/** Where the panel puts a server that isn't created yet. */
export interface ServerPlacement {
    nodeId: number | null
    storageId: number | null
    network: ServerNetwork | null
    /** All of the node's, the bridges' own first. */
    networks: ServerNetwork[]
    problem: PlacementProblem | null
    message: string | null
}

export interface PlacementQuestion {
    /** Null leaves the node to the panel, which keeps to `nodeTags`. */
    nodeId: number | null
    nodeTags?: string[]
    storageId?: number | null
    /** The bridge chosen by hand, with the VLAN on it; null is the bridge's own. */
    network?: { networkInterfaceId: number; vlanTag: number | null } | null
    cpu?: number
    /** Bytes. */
    memory?: number
    /** Bytes. */
    disk?: number
    ipv4Count: number
    ipv6Count: number
}

const placementRoute =
    ServerPlacementController.show['/api/admin/servers/placement']

export const placementQuery = (question: PlacementQuestion) =>
    queryOptions({
        queryKey: [...serverQueries.all(), 'placement', question] as const,
        queryFn: async () =>
            (
                await apiFetch<DataResponse<ServerPlacement>>(
                    placementRoute(),
                    {
                        params: {
                            node_id: question.nodeId ?? undefined,
                            node_tags:
                                question.nodeId === null
                                    ? question.nodeTags
                                    : undefined,
                            storage_id: question.storageId ?? undefined,
                            network_interface_id:
                                question.network?.networkInterfaceId,
                            vlan_tag: question.network
                                ? (question.network.vlanTag ?? '')
                                : undefined,
                            cpu: question.cpu,
                            memory: question.memory,
                            disk: question.disk,
                            addresses_ipv4_count: question.ipv4Count,
                            addresses_ipv6_count: question.ipv6Count,
                        },
                    }
                )
            ).data,
        placeholderData: keepPreviousData,
        // Other servers take addresses too.
        staleTime: 15_000,
    })
