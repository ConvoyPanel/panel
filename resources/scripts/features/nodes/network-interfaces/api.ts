import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import {
    NetworkInterface,
    NodeBridge,
    NodeDnsClient,
    Vlan,
} from '@/types/network-interface.ts'
import { isIpAddress } from '@/utils/validation.ts'
import NetworkInterfaceController from '@/wayfinder/actions/App/Http/Controllers/Admin/Nodes/NetworkInterfaceController'
import VlanController from '@/wayfinder/actions/App/Http/Controllers/Admin/Nodes/VlanController'
import { t } from '@lingui/core/macro'
import { queryOptions, useQuery, useQueryClient } from '@tanstack/react-query'
import { useParams } from '@tanstack/react-router'
import { useEffect, useRef } from 'react'
import { z } from 'zod'

import { type DataResponse, apiFetch } from '@/lib/api'
import {
    rawDataToNetworkInterface,
    rawDataToNodeBridge,
    rawDataToVlan,
} from '@/lib/transformers/network-interface.ts'

const vlanTagSchema = z.preprocess(
    value => (value === '' || value == null ? null : value),
    z.coerce.number().int().min(1).max(4094).nullable()
)

const portSchema = z.preprocess(
    value => (value === '' || value == null ? null : value),
    z.coerce.number().int().min(1).max(65535).nullable()
)

const forwardingFields = {
    isForwardingPorts: z.boolean(),
    portForwardStart: portSchema,
    portForwardEnd: portSchema,
    portForwardLimit: z.preprocess(
        value => (value === '' || value == null ? null : value),
        z.coerce.number().int().min(1).max(65535).nullable()
    ),
    publicAddress: z.string().max(255),
}

type ForwardingValues = {
    isForwardingPorts: boolean
    portForwardStart: number | null
    portForwardEnd: number | null
}

const requireRange = (data: ForwardingValues, ctx: z.RefinementCtx) => {
    if (!data.isForwardingPorts) return

    if (data.portForwardStart === null) {
        ctx.addIssue({
            code: 'custom',
            path: ['portForwardStart'],
            message: t`Enter the first port.`,
        })
    }

    if (data.portForwardEnd === null) {
        ctx.addIssue({
            code: 'custom',
            path: ['portForwardEnd'],
            message: t`Enter the last port.`,
        })
    }

    if (
        data.portForwardStart !== null &&
        data.portForwardEnd !== null &&
        data.portForwardEnd < data.portForwardStart
    ) {
        ctx.addIssue({
            code: 'custom',
            path: ['portForwardEnd'],
            message: t`The last port can’t be lower than the first.`,
        })
    }
}

export const networkInterfaceSchema = z
    .object({
        name: z.string().min(1).max(40),
        description: z.string().max(191),
        isVlanAware: z.boolean(),
        vlanTag: vlanTagSchema,
        // Left out when adding one, which takes the default: on.
        isPlacementTarget: z.boolean().optional(),
        // Only on a NAT network made in Convoy.
        serversReachEachOther: z.boolean().optional(),
        ...forwardingFields,
    })
    .superRefine(requireRange)

export const natNetworkSchema = z
    .object({
        name: z
            .string()
            .min(2)
            .max(8)
            .regex(/^[a-z][a-z0-9]*$/, {
                error: () =>
                    t`Use lowercase letters and digits, starting with a letter.`,
            }),
        cidr: z
            .string()
            .min(1, { error: () => t`Enter a private IPv4 network.` }),
        description: z.string().max(191),
        serversReachEachOther: z.boolean(),
        ...forwardingFields,
    })
    .superRefine(requireRange)

type ForwardingKey = keyof typeof forwardingFields
type InterfaceInput = z.infer<typeof networkInterfaceSchema>

/**
 * Leave the forwarding fields out to keep what the interface has. Leave
 * `isVlanAware` out for a bridge Proxmox lists: the panel reads it from there.
 */
export type NetworkInterfacePayload = Omit<
    InterfaceInput,
    ForwardingKey | 'isVlanAware'
> &
    Partial<Pick<InterfaceInput, ForwardingKey | 'isVlanAware'>>

/** The forwarding fields as the API takes them; all null when it's off. */
const forwardingPayload = (payload: NetworkInterfacePayload) =>
    payload.isForwardingPorts === undefined
        ? {}
        : payload.isForwardingPorts
          ? {
                port_forward_start: payload.portForwardStart,
                port_forward_end: payload.portForwardEnd,
                port_forward_limit: payload.portForwardLimit,
                public_address: payload.publicAddress || null,
            }
          : {
                port_forward_start: null,
                port_forward_end: null,
                port_forward_limit: null,
                public_address: null,
            }

/** A form's forwarding values for an existing interface. */
export const forwardingValues = (networkInterface?: NetworkInterface) => ({
    isForwardingPorts: networkInterface?.portForwardStart != null,
    portForwardStart: (networkInterface?.portForwardStart ?? '') as
        | number
        | string
        | null,
    portForwardEnd: (networkInterface?.portForwardEnd ?? '') as
        | number
        | string
        | null,
    portForwardLimit: (networkInterface?.portForwardLimit ?? null) as
        | number
        | string
        | null,
    publicAddress: networkInterface?.publicAddress ?? '',
})

// NetworkInterfaceController is served under both the panel (`/api/admin`) and
// Application (`/api/application`) prefixes, so Wayfinder emits URI-keyed
// dictionaries — reference the admin route explicitly.
const indexRoute =
    NetworkInterfaceController.index[
        '/api/admin/nodes/{node}/network-interfaces'
    ]
const bridgesRoute =
    NetworkInterfaceController.fetchFromProxmox[
        '/api/admin/nodes/{node}/network-interfaces/proxmox'
    ]
const natStoreRoute =
    NetworkInterfaceController.storeNat[
        '/api/admin/nodes/{node}/network-interfaces/nat'
    ]
const natWarningsRoute =
    NetworkInterfaceController.natWarnings[
        '/api/admin/nodes/{node}/network-interfaces/nat'
    ]
const accessRoute =
    NetworkInterfaceController.updateAccess[
        '/api/admin/nodes/{node}/network-interfaces/{network_interface}/node-access'
    ]
const dnsClientsRoute =
    NetworkInterfaceController.dnsClients[
        '/api/admin/nodes/{node}/network-interfaces/{network_interface}/node-access/dns-clients'
    ]
const storeRoute =
    NetworkInterfaceController.store[
        '/api/admin/nodes/{node}/network-interfaces'
    ]
const updateRoute =
    NetworkInterfaceController.update[
        '/api/admin/nodes/{node}/network-interfaces/{network_interface}'
    ]
const destroyRoute =
    NetworkInterfaceController.destroy[
        '/api/admin/nodes/{node}/network-interfaces/{network_interface}'
    ]

export const getNetworkInterfaces = async (
    nodeId: number
): Promise<NetworkInterface[]> => {
    const { data } = await apiFetch<DataResponse<any[]>>(indexRoute(nodeId))

    return data.map(rawDataToNetworkInterface)
}

export const getNodeBridges = async (nodeId: number): Promise<NodeBridge[]> => {
    const { data } = await apiFetch<DataResponse<any[]>>(bridgesRoute(nodeId))

    return data.map(rawDataToNodeBridge)
}

/** Whether creating a NAT network runs the node's own network commands again. */
const getNatWarnings = async (
    nodeId: number
): Promise<{ rerunsCommands: boolean }> =>
    (
        await apiFetch<DataResponse<{ rerunsCommands: boolean }>>(
            natWarningsRoute(nodeId)
        )
    ).data

/** The servers on a bridge that use the node for DNS, and lose it with the block. */
const getDnsClients = async (
    nodeId: number,
    id: number
): Promise<NodeDnsClient[]> =>
    (
        await apiFetch<DataResponse<NodeDnsClient[]>>(
            dnsClientsRoute({ node: nodeId, network_interface: id })
        )
    ).data

/** Just changed: Anchor has yet to confirm a block, or the panel to look who it waits for. */
const isSettlingAccess = ({ nodeAccess }: NetworkInterface) =>
    nodeAccess?.state === 'blocking' ||
    (nodeAccess?.state === 'waiting' && nodeAccess.waitingServersCount === 0)

export const networkInterfaceQueries = {
    all: (nodeId: number) =>
        ['admin', 'nodes', nodeId, 'network-interfaces'] as const,
    list: (nodeId: number) =>
        queryOptions({
            queryKey: networkInterfaceQueries.all(nodeId),
            queryFn: () => getNetworkInterfaces(nodeId),
            enabled: !!nodeId,
            // Anchor confirms a block within seconds.
            refetchInterval: query =>
                query.state.data?.some(isSettlingAccess) ? 3_000 : false,
        }),
    dnsClients: (nodeId: number, id: number) =>
        queryOptions({
            queryKey: [
                ...networkInterfaceQueries.all(nodeId),
                id,
                'dns-clients',
            ] as const,
            queryFn: () => getDnsClients(nodeId, id),
            retry: false,
            // Read from the servers' settings in Proxmox when it's asked for.
            staleTime: 0,
            gcTime: 0,
        }),
    bridges: (nodeId: number) =>
        queryOptions({
            queryKey: [
                ...networkInterfaceQueries.all(nodeId),
                'proxmox',
            ] as const,
            queryFn: () => getNodeBridges(nodeId),
            enabled: !!nodeId,
            // An unreachable node is a settled answer; retrying only holds the
            // page on a stale state for longer.
            retry: false,
            staleTime: 15_000,
        }),
    natWarnings: (nodeId: number) =>
        queryOptions({
            queryKey: [
                ...networkInterfaceQueries.all(nodeId),
                'nat-warnings',
            ] as const,
            queryFn: () => getNatWarnings(nodeId),
            retry: false,
            staleTime: 15_000,
        }),
}

export const useNodeBridges = (nodeId: number, enabled = true) =>
    useQuery({
        ...networkInterfaceQueries.bridges(nodeId),
        enabled: enabled && !!nodeId,
    })

/**
 * Reading the node's bridges also brings each saved interface's VLAN settings
 * up to date from Proxmox, and what its servers can reach on the node. So the
 * list is refetched once per answer.
 */
export const useRefetchStaleInterfaces = (
    nodeId: number,
    interfaces: NetworkInterface[] | undefined,
    bridges: NodeBridge[] | undefined
) => {
    const queryClient = useQueryClient()
    const checked = useRef<NodeBridge[] | undefined>(undefined)

    useEffect(() => {
        if (!interfaces || !bridges || checked.current === bridges) return

        checked.current = bridges

        void queryClient.invalidateQueries({
            queryKey: networkInterfaceQueries.all(nodeId),
            exact: true,
        })
    }, [queryClient, nodeId, interfaces, bridges])
}

export const useNetworkInterfaces = (id?: number | null) => {
    const { nodeId: routeNodeId } = useParams({ strict: false })
    const nodeId = id ?? Number(routeNodeId)

    return useQuery({
        ...networkInterfaceQueries.list(nodeId),
        enabled: useAdminPermission('nodes.read') && !!nodeId,
    })
}

export const createNetworkInterface = async (
    nodeId: number,
    payload: NetworkInterfacePayload
) =>
    rawDataToNetworkInterface(
        (
            await apiFetch<DataResponse<unknown>>(storeRoute(nodeId), {
                body: {
                    name: payload.name,
                    description: payload.description,
                    is_vlan_aware: payload.isVlanAware,
                    vlan_tag: payload.vlanTag,
                    ...forwardingPayload(payload),
                },
            })
        ).data
    )

export const createNatNetwork = async (
    nodeId: number,
    payload: z.infer<typeof natNetworkSchema>
) =>
    rawDataToNetworkInterface(
        (
            await apiFetch<DataResponse<unknown>>(natStoreRoute(nodeId), {
                body: {
                    name: payload.name,
                    cidr: payload.cidr,
                    description: payload.description,
                    is_isolated: !payload.serversReachEachOther,
                    ...forwardingPayload({
                        ...payload,
                        isVlanAware: false,
                        vlanTag: null,
                    }),
                },
            })
        ).data
    )

export const updateNetworkInterface = async (
    nodeId: number,
    interfaceId: number,
    payload: NetworkInterfacePayload
) =>
    rawDataToNetworkInterface(
        (
            await apiFetch<DataResponse<unknown>>(
                updateRoute({ node: nodeId, network_interface: interfaceId }),
                {
                    body: {
                        name: payload.name,
                        description: payload.description,
                        is_vlan_aware: payload.isVlanAware,
                        vlan_tag: payload.vlanTag,
                        is_placement_target: payload.isPlacementTarget,
                        is_isolated:
                            payload.serversReachEachOther === undefined
                                ? undefined
                                : !payload.serversReachEachOther,
                        ...forwardingPayload(payload),
                    },
                }
            )
        ).data
    )

export const deleteNetworkInterface = async (
    nodeId: number,
    interfaceId: number
): Promise<void> => {
    await apiFetch(
        destroyRoute({ node: nodeId, network_interface: interfaceId })
    )
}

/**
 * VLANs are cached inside their interface rather than under a key of their own,
 * so every VLAN mutation edits the interface list in place. Server counts are
 * left as the API last reported them: declaring or renaming a VLAN never moves
 * a server onto or off it.
 */
export const withVlans =
    (interfaceId: number, update: (vlans: Vlan[]) => Vlan[]) =>
    (interfaces: NetworkInterface[] | undefined) =>
        interfaces?.map(item =>
            item.id === interfaceId
                ? { ...item, vlans: update(item.vlans) }
                : item
        )

const byTag = (a: Vlan, b: Vlan) => a.tag - b.tag

/**
 * Declaring a VLAN can adopt a tag that was already in use, in which case the
 * undeclared entry the list was showing is the same VLAN — replace it rather
 * than end up with the tag twice.
 */
export const upsertVlan = (vlan: Vlan) => (vlans: Vlan[]) =>
    [...vlans.filter(item => item.tag !== vlan.tag), vlan].sort(byTag)

/**
 * Deleting a declaration does not clear the tag off any server, so a VLAN that
 * still has members stays in the list — as undeclared.
 */
export const removeVlan = (vlan: Vlan) => (vlans: Vlan[]) =>
    vlans.flatMap(item => {
        if (item.id !== vlan.id) return [item]

        return item.serversCount > 0
            ? [{ ...item, id: null, name: null, description: null }]
            : []
    })

const vlanStoreRoute =
    VlanController.store[
        '/api/admin/nodes/{node}/network-interfaces/{network_interface}/vlans'
    ]
const vlanUpdateRoute =
    VlanController.update[
        '/api/admin/nodes/{node}/network-interfaces/{network_interface}/vlans/{vlan}'
    ]
const vlanDestroyRoute =
    VlanController.destroy[
        '/api/admin/nodes/{node}/network-interfaces/{network_interface}/vlans/{vlan}'
    ]

export const vlanSchema = z.object({
    tag: z.coerce.number().int().min(1).max(4094),
    name: z.string().max(40),
    description: z.string().max(191),
})

export const createVlan = async (
    nodeId: number,
    interfaceId: number,
    payload: z.infer<typeof vlanSchema>
): Promise<Vlan> =>
    rawDataToVlan(
        (
            await apiFetch<DataResponse<unknown>>(
                vlanStoreRoute({
                    node: nodeId,
                    network_interface: interfaceId,
                }),
                { body: payload }
            )
        ).data
    )

export const updateVlan = async (
    nodeId: number,
    interfaceId: number,
    vlanId: number,
    payload: z.infer<typeof vlanSchema>
): Promise<Vlan> =>
    rawDataToVlan(
        (
            await apiFetch<DataResponse<unknown>>(
                vlanUpdateRoute({
                    node: nodeId,
                    network_interface: interfaceId,
                    vlan: vlanId,
                }),
                { body: payload }
            )
        ).data
    )

export const deleteVlan = async (
    nodeId: number,
    interfaceId: number,
    vlanId: number
): Promise<void> => {
    await apiFetch(
        vlanDestroyRoute({
            node: nodeId,
            network_interface: interfaceId,
            vlan: vlanId,
        })
    )
}

/** Addresses in one field, with spaces or commas between them. */
const parseAddresses = (value: string) =>
    value.split(/[\s,]+/).filter(entry => entry !== '')

export const blockAccessSchema = z.object({
    allowedAddresses: z.string().superRefine((value, context) => {
        const wrong = parseAddresses(value).find(entry => !isIpAddress(entry))

        if (wrong) {
            context.addIssue({
                code: 'custom',
                message: t`${wrong} isn't an IP address.`,
            })
        }
    }),
    replaceNameservers: z.boolean(),
})

/** Keep the servers on a bridge off their node, or `null` to let them again. */
export const updateNodeAccess = async (
    nodeId: number,
    id: number,
    block: z.infer<typeof blockAccessSchema> | null
) =>
    rawDataToNetworkInterface(
        (
            await apiFetch<DataResponse<unknown>>(
                accessRoute({ node: nodeId, network_interface: id }),
                {
                    body: block
                        ? {
                              is_blocked: true,
                              allowed_addresses: parseAddresses(
                                  block.allowedAddresses
                              ),
                              replace_nameservers: block.replaceNameservers,
                          }
                        : { is_blocked: false },
                }
            )
        ).data
    )
