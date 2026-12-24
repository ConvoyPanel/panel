import {
    checkGateway,
    networkFields,
    poolNodeFields,
    toBlockRange,
} from '@/features/ipam/network.ts'
import type {
    AddressBlockGroup,
    PaginatedAddressBlockGroups,
} from '@/types/address-block-group.ts'
import type { IpamSummary } from '@/types/ipam-summary.ts'
import type {
    NetworkInterface,
    PaginatedNetworkInterfaces,
} from '@/types/network-interface.ts'
import {
    type PaginatedResult,
    type QueryBuilderParams,
    withQueryBuilderParams,
} from '@/utils/http.ts'
import { parseNameservers } from '@/utils/nameservers.ts'
import AddressBlockGroupController from '@/wayfinder/actions/App/Http/Controllers/Admin/AddressBlockGroupController'
import { keepPreviousData, queryOptions, useQuery } from '@tanstack/react-query'
import { useParams } from '@tanstack/react-router'
import { z } from 'zod'

import { type DataResponse, type PaginatedResponse, apiFetch } from '@/lib/api'
import { queryClient } from '@/lib/query-client.ts'
import { rawDataToAddressBlockGroup } from '@/lib/transformers/address-block-group.ts'

export type AddressBlockGroupQueryParams = QueryBuilderParams<
    '*' | 'name' | 'description' | 'node_id'
>
export type AttachedNodesQueryParams = QueryBuilderParams<'*' | 'id'>
export type CompatibleServerQueryParams = QueryBuilderParams<
    '*' | 'node_id' | 'user_id' | 'name'
>
export type ServerInclude = 'node'

export const addressBlockGroupSchema = z.object({
    name: z.string().min(1).max(40),
    description: z.string().max(191),
    // Spaces or commas between them; blank uses the node's or the panel's.
    nameservers: z.string(),
})

/** A pool with its first network, and the bridge that uses it once there is a node. */
export const newPoolSchema = (hasNodes: boolean) =>
    z
        .object({
            name: z.string().min(1).max(40),
            ...networkFields,
            ...poolNodeFields,
            ...(hasNodes
                ? {}
                : { nodeId: z.string(), networkInterfaceId: z.string() }),
        })
        .superRefine(checkGateway)

const blockGroupBody = ({
    nameservers,
    ...rest
}: z.infer<typeof addressBlockGroupSchema>) => ({
    ...rest,
    nameservers: parseNameservers(nameservers),
})

// AddressBlockGroupController is served under both the panel (`/api/admin`) and
// Application (`/api/application`) prefixes, so Wayfinder emits URI-keyed
// dictionaries — reference the admin route explicitly.
const indexRoute =
    AddressBlockGroupController.index['/api/admin/address-block-groups']
const summaryRoute =
    AddressBlockGroupController.summary[
        '/api/admin/address-block-groups/summary'
    ]
const showRoute =
    AddressBlockGroupController.show[
        '/api/admin/address-block-groups/{address_block_group}'
    ]
const storeRoute =
    AddressBlockGroupController.store['/api/admin/address-block-groups']
const updateRoute =
    AddressBlockGroupController.update[
        '/api/admin/address-block-groups/{address_block_group}'
    ]
const destroyRoute =
    AddressBlockGroupController.destroy[
        '/api/admin/address-block-groups/{address_block_group}'
    ]
const compatibleServersRoute =
    AddressBlockGroupController.getCompatibleServers[
        '/api/admin/address-block-groups/{address_block_group}/compatible-servers'
    ]
const attachedNodesRoute =
    AddressBlockGroupController.getAttachedNodes[
        '/api/admin/address-block-groups/{address_block_group}/nodes'
    ]
const attachNodeRoute =
    AddressBlockGroupController.attachNode[
        '/api/admin/address-block-groups/{address_block_group}/nodes'
    ]
const detachNodeRoute =
    AddressBlockGroupController.detachNode[
        '/api/admin/address-block-groups/{address_block_group}/nodes/{node}'
    ]

export const getAddressBlockGroups = async (
    params: AddressBlockGroupQueryParams
): Promise<PaginatedAddressBlockGroups> => {
    const res = await apiFetch<PaginatedResponse<AddressBlockGroup>>(
        indexRoute(),
        { params: withQueryBuilderParams(params) }
    )

    return { items: res.data, pagination: res.pagination }
}

/**
 * Totals across every pool, for the index's headline tiles.
 *
 * A separate request rather than a sum of the table's rows: the table is one page of pools, and a
 * headline that quietly means "of the rows you can see" is wrong as soon as there are two pages.
 */
const getIpamSummary = async (): Promise<IpamSummary> =>
    (await apiFetch<DataResponse<IpamSummary>>(summaryRoute())).data

const getAddressBlockGroup = async (id: number) =>
    rawDataToAddressBlockGroup(
        (await apiFetch<DataResponse<unknown>>(showRoute(id))).data
    )

const getAttachedNodes = async (
    addressBlockGroupId: number,
    params: AttachedNodesQueryParams
): Promise<PaginatedNetworkInterfaces> => {
    const res = await apiFetch<PaginatedResponse<NetworkInterface>>(
        attachedNodesRoute(addressBlockGroupId),
        { params: withQueryBuilderParams(params) }
    )

    return { items: res.data, pagination: res.pagination }
}

/** Without `servers.read`, the API gives the id, uuid and name alone. */
export type CompatibleServer = Pick<
    App.Data.Server.ServerData,
    'id' | 'uuid' | 'name'
> & { node?: { displayName: string } }

export const getCompatibleServers = async (
    addressBlockGroupId: number,
    params: CompatibleServerQueryParams,
    include?: ServerInclude[]
): Promise<PaginatedResult<CompatibleServer>> => {
    const res = await apiFetch<PaginatedResponse<CompatibleServer>>(
        compatibleServersRoute(addressBlockGroupId),
        {
            params: {
                ...withQueryBuilderParams(params),
                include: include?.join(','),
            },
        }
    )

    return { items: res.data, pagination: res.pagination }
}

export const addressBlockGroupQueries = {
    all: () => ['admin', 'address-block-groups'] as const,
    lists: () => [...addressBlockGroupQueries.all(), 'list'] as const,
    list: (params: AddressBlockGroupQueryParams) =>
        queryOptions({
            queryKey: [...addressBlockGroupQueries.lists(), params] as const,
            queryFn: () => getAddressBlockGroups(params),
            placeholderData: keepPreviousData,
        }),
    summary: () =>
        queryOptions({
            queryKey: [...addressBlockGroupQueries.all(), 'summary'] as const,
            queryFn: getIpamSummary,
        }),
    details: () => [...addressBlockGroupQueries.all(), 'detail'] as const,
    detail: (id: number) =>
        queryOptions({
            queryKey: [...addressBlockGroupQueries.details(), id] as const,
            queryFn: () => getAddressBlockGroup(id),
        }),
    nodes: (id: number | null | undefined, params: AttachedNodesQueryParams) =>
        queryOptions({
            queryKey: [
                ...addressBlockGroupQueries.all(),
                id,
                'nodes',
                params,
            ] as const,
            queryFn: () => getAttachedNodes(id!, params),
            enabled: !!id,
            placeholderData: keepPreviousData,
        }),
}

export const useAddressBlockGroups = (params: AddressBlockGroupQueryParams) =>
    useQuery(addressBlockGroupQueries.list(params))

export const useIpamSummary = () => useQuery(addressBlockGroupQueries.summary())

/** Loads the pool before its page renders, so a 404 can become the not-found page. */
export const preloadAddressBlockGroup = (id: number) =>
    queryClient.ensureQueryData(addressBlockGroupQueries.detail(id))

export const useAddressBlockGroup = () => {
    const params = useParams({ strict: false }) as {
        addressBlockGroupId: number
    }

    return useQuery(
        addressBlockGroupQueries.detail(Number(params.addressBlockGroupId))
    )
}

export const useAttachedNodes = (
    addressBlockGroupId: number | null | undefined,
    params: AttachedNodesQueryParams
) => useQuery(addressBlockGroupQueries.nodes(addressBlockGroupId, params))

export const createAddressBlockGroup = async (
    values: z.infer<ReturnType<typeof newPoolSchema>>
) => {
    const { gateway, prefixLengthTo } = toBlockRange(values)

    return rawDataToAddressBlockGroup(
        (
            await apiFetch<DataResponse<unknown>>(storeRoute(), {
                body: {
                    name: values.name,
                    cidr: values.network.trim(),
                    gateway: gateway || null,
                    prefix_length_to: prefixLengthTo,
                    network_interface_id: values.networkInterfaceId
                        ? Number(values.networkInterfaceId)
                        : null,
                    vlan_tag: values.vlanTag ? Number(values.vlanTag) : null,
                },
            })
        ).data
    )
}

export const updateAddressBlockGroup = async (
    id: number,
    params: z.infer<typeof addressBlockGroupSchema>
) =>
    rawDataToAddressBlockGroup(
        (
            await apiFetch<DataResponse<unknown>>(updateRoute(id), {
                body: blockGroupBody(params),
            })
        ).data
    )

export const deleteAddressBlockGroup = async (id: number): Promise<void> => {
    await apiFetch(destroyRoute(id))
}

/** Attaches the pool to a bridge, for one VLAN on it or, with null, any. */
export const attachNode = async (
    addressBlockGroupId: number,
    networkInterfaceId: number,
    vlanTag: number | null = null
): Promise<void> => {
    await apiFetch(attachNodeRoute(addressBlockGroupId), {
        body: { network_interface_id: networkInterfaceId, vlan_tag: vlanTag },
    })
}

/** Detaches the pool from one bridge on the node. */
export const detachNode = async (
    addressBlockGroupId: number,
    nodeId: number,
    networkInterfaceId: number
): Promise<void> => {
    await apiFetch(
        detachNodeRoute(
            { address_block_group: addressBlockGroupId, node: nodeId },
            { query: { network_interface_id: networkInterfaceId } }
        )
    )
}
