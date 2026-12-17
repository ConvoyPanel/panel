import type { Address } from '@/types/address.ts'
import { AddressState } from '@/types/address.ts'
import { withQueryBuilderParams } from '@/utils/http.ts'
import NodeAddressController from '@/wayfinder/actions/App/Http/Controllers/Admin/Nodes/AddressController'
import ServerAddressController from '@/wayfinder/actions/App/Http/Controllers/Admin/ServerAddressController'
import {
    queryOptions,
    useMutation,
    useQuery,
    useQueryClient,
} from '@tanstack/react-query'

import { type DataResponse, type PaginatedResponse, apiFetch } from '@/lib/api'
import { rawDataToAddress } from '@/lib/transformers/address.ts'

export type ServerAddress = App.Data.Server.ServerAddressData

// Served under both the panel (`/api/admin`) and Application
// (`/api/application`) prefixes, so Wayfinder emits URI-keyed dictionaries.
const indexRoute =
    ServerAddressController.index['/api/admin/servers/{server}/addresses']
const storeRoute =
    ServerAddressController.store['/api/admin/servers/{server}/addresses']
const primaryRoute =
    ServerAddressController.primary[
        '/api/admin/servers/{server}/addresses/{address}/primary'
    ]
const destroyRoute =
    ServerAddressController.destroy[
        '/api/admin/servers/{server}/addresses/{address}'
    ]
const nodeAddressesRoute =
    NodeAddressController.index['/api/admin/nodes/{node}/addresses']
const resolveRoute =
    NodeAddressController.resolve['/api/admin/nodes/{node}/addresses/resolve']

export const serverAddressQueries = {
    all: (serverId: number) =>
        ['admin', 'servers', serverId, 'addresses'] as const,

    list: (serverId: number) =>
        queryOptions({
            queryKey: serverAddressQueries.all(serverId),
            queryFn: async () =>
                (
                    await apiFetch<DataResponse<ServerAddress[]>>(
                        indexRoute(String(serverId))
                    )
                ).data,
        }),
}

export const useServerAddresses = (serverId: number) =>
    useQuery(serverAddressQueries.list(serverId))

/** Each change answers with the server's addresses as they now are. */
const useAddressMutation = <T>(
    serverId: number,
    request: (input: T) => Promise<DataResponse<ServerAddress[]>>
) => {
    const queryClient = useQueryClient()

    return useMutation({
        mutationFn: async (input: T) => (await request(input)).data,
        onSuccess: addresses => {
            queryClient.setQueryData(
                serverAddressQueries.all(serverId),
                addresses
            )
            // The pickers' lists of free addresses are out of date too.
            void queryClient.invalidateQueries({
                queryKey: ['admin', 'nodes'],
                predicate: query => query.queryKey.includes('addresses'),
            })
        },
    })
}

export const useAddServerAddresses = (serverId: number) =>
    useAddressMutation(serverId, (addressIds: number[]) =>
        apiFetch(storeRoute(String(serverId)), {
            body: { address_ids: addressIds },
        })
    )

export const useMakePrimaryAddress = (serverId: number) =>
    useAddressMutation(serverId, (addressId: number) =>
        apiFetch(primaryRoute([String(serverId), addressId]))
    )

export const useRemoveServerAddress = (serverId: number) =>
    useAddressMutation(serverId, (addressId: number) =>
        apiFetch(destroyRoute([String(serverId), addressId]))
    )

export const FREE_ADDRESSES_PER_PAGE = 25

/**
 * Free addresses a server on this node can take: on one bridge when it has
 * one, else on any of the node's bridges.
 */
export const getFreeAddresses = async ({
    nodeId,
    networkInterfaceId,
    vlanTag = null,
    query,
    page,
}: {
    nodeId: number
    networkInterfaceId: number | null
    /** The server's own VLAN tag on the bridge, for the pools that serve it. */
    vlanTag?: number | null
    query: string
    page: number
}): Promise<Address[]> => {
    const res = await apiFetch<PaginatedResponse<Address>>(
        nodeAddressesRoute(nodeId),
        {
            params: {
                ...withQueryBuilderParams({
                    page,
                    perPage: FREE_ADDRESSES_PER_PAGE,
                    filters: {
                        '*': query,
                        'state': AddressState.Available,
                        'network_interface_id': networkInterfaceId ?? undefined,
                        'vlan_tag': vlanTag ?? undefined,
                    },
                    sorts: { ip: 'asc' },
                }),
            },
        }
    )

    return res.items.map(rawDataToAddress)
}

/**
 * An address someone typed, as a free address a server on this node can take.
 * In a large IPv4 pool or an IPv6 one it usually isn't stored until now, so
 * it can't be found by searching. A 422 says why it can't be used.
 */
export const resolveAddress = async ({
    nodeId,
    networkInterfaceId,
    vlanTag = null,
    ip,
}: {
    nodeId: number
    networkInterfaceId: number | null
    vlanTag?: number | null
    ip: string
}): Promise<Address> =>
    rawDataToAddress(
        (
            await apiFetch<DataResponse<unknown>>(resolveRoute(nodeId), {
                body: {
                    ip,
                    network_interface_id: networkInterfaceId,
                    vlan_tag: vlanTag,
                },
            })
        ).data
    )
