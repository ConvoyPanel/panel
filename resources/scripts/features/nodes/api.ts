import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import {
    overagePenaltyFields,
    overagePenaltyPayload,
    refineOveragePenalty,
} from '@/features/bandwidth/overage-penalty.ts'
import type { Node, NodeStatus, PaginatedNodes } from '@/types/node.ts'
import {
    type QueryBuilderParams,
    withQueryBuilderParams,
} from '@/utils/http.ts'
import { parseNameservers } from '@/utils/nameservers.ts'
import { hostname } from '@/utils/validation.ts'
import ClusterController from '@/wayfinder/actions/App/Http/Controllers/Admin/ClusterController'
import NodeConnectionTestController from '@/wayfinder/actions/App/Http/Controllers/Admin/Nodes/NodeConnectionTestController'
import NodeController from '@/wayfinder/actions/App/Http/Controllers/Admin/Nodes/NodeController'
import NodeStatusController from '@/wayfinder/actions/App/Http/Controllers/Admin/Nodes/NodeStatusController'
import { t } from '@lingui/core/macro'
import { useDebouncedValue } from '@mantine/hooks'
import {
    keepPreviousData,
    queryOptions,
    useMutation,
    useQuery,
} from '@tanstack/react-query'
import { useParams } from '@tanstack/react-router'
import { z } from 'zod'

import { type DataResponse, type PaginatedResponse, apiFetch } from '@/lib/api'
import { pollUntilNotFound, queryClient } from '@/lib/query-client.ts'
import {
    rawDataToConnectionResult,
    rawDataToNodeStatus,
} from '@/lib/transformers/node.ts'

export type NodeQueryParams = QueryBuilderParams<
    | '*'
    | 'id'
    | 'display_name'
    | 'fqdn'
    | 'tags'
    | 'updates'
    | 'relay_id'
    | 'agent_enrollment_key_id',
    'id' | 'displayName' | 'fqdn' | 'status' | 'memory'
>

/** Lowercase letters, digits and hyphens, as the panel stores them. */
export const tagsSchema = z
    .array(z.string())
    .max(32, { error: () => t`A node can have up to 32 tags` })
    .refine(tags => tags.every(tag => /^[a-z0-9][a-z0-9-]{0,62}$/.test(tag)), {
        error: () => t`Tags can only use lowercase letters, digits and hyphens`,
    })

/**
 * An address without what comes along when it's copied from a browser or a
 * config file: scheme, path, IPv6 brackets and Anchor's port. As the panel
 * stores it.
 */
const bareAddress = (address: string) =>
    address
        .trim()
        .replace(/^https?:\/\//i, '')
        .replace(/[/?#].*$/s, '')
        .replace(/^(\[[^\]]*\]|[^:]*):2115$/, '$1')
        .replace(/^\[(.*)\]$/, '$1')

const nodeAddress = z
    .string()
    .transform(bareAddress)
    .pipe(
        z
            .string()
            .min(1, { error: () => t`Address is required` })
            .max(191)
            .refine(
                address =>
                    z.ipv6().safeParse(address).success ||
                    hostname().safeParse(address).success,
                {
                    error: () =>
                        t`Enter an IP address or a name, without a port.`,
                }
            )
    )

export const nodeSchema = z.object({
    displayName: z
        .string()
        .min(1, { error: () => t`Display name is required` })
        .max(191, { error: () => t`Display name can't exceed 191 characters` }),
    tags: tagsSchema,
    fqdn: nodeAddress,
    name: z.string().min(1).max(191),
    shouldVerifyTls: z.boolean(),
    socketCount: z.coerce
        .number()
        .int()
        .min(1, { error: () => t`Invalid` }),
    coreCount: z.coerce
        .number()
        .int()
        .min(1, { error: () => t`Invalid` }),
    cpuCount: z.coerce
        .number()
        .int()
        .min(1, { error: () => t`Invalid` }),
    memory: z.coerce
        .number()
        .int()
        .min(1, { error: () => t`Invalid` }),
    memoryOverallocate: z.coerce
        .number()
        .int()
        .min(0, { error: () => t`Invalid` }),
    // Blank is no limit.
    cpuOverallocate: z.preprocess(
        value => (value === '' || value == null ? null : value),
        z.coerce
            .number()
            .int()
            .min(0, { error: () => t`Invalid` })
            .nullable()
    ),
    isAcceptingServers: z.boolean(),
    // Spaces or commas between them; blank is none.
    nameservers: z.string(),
})

// NodeController is served under both the panel (`/api/admin`) and Application
// (`/api/application`) prefixes, so Wayfinder emits URI-keyed dictionaries —
// reference the admin route explicitly.
const indexRoute = NodeController.index['/api/admin/nodes']
const showRoute = NodeController.show['/api/admin/nodes/{node}']
const statusRoute = NodeStatusController['/api/admin/nodes/{node}/status']
const updateRoute = NodeController.update['/api/admin/nodes/{node}']
const destroyRoute = NodeController.destroy['/api/admin/nodes/{node}']
const tagsRoute = NodeController.tags['/api/admin/nodes/tags']
const updatesRoute = NodeController.updates['/api/admin/nodes/updates']
const testConnectionRoute =
    NodeConnectionTestController['/api/admin/nodes/{node}/test-connection']

export const nodeUpdateSchema = refineOveragePenalty(
    nodeSchema.extend(overagePenaltyFields)
)

export const getNodes = async (
    params: NodeQueryParams
): Promise<PaginatedNodes> => {
    const res = await apiFetch<PaginatedResponse<Node>>(indexRoute(), {
        params: withQueryBuilderParams(params),
    })

    return { items: res.data, pagination: res.pagination }
}

/**
 * Refused while any server is still on the node, unless `force` is set: then
 * the node's servers are removed from Convoy with it, and nothing on the node
 * is touched.
 */
export const deleteNode = async (
    id: number,
    { force = false }: { force?: boolean } = {}
): Promise<void> => {
    await apiFetch(destroyRoute(id), {
        body: force ? { force: true } : undefined,
    })
}

const getNode = async (id: number): Promise<Node> =>
    (await apiFetch<DataResponse<Node>>(showRoute(id))).data

/** `check` asks a node that is known to be down too, which can take seconds. */
const getNodeStatus = async (id: number, check = false): Promise<NodeStatus> =>
    rawDataToNodeStatus(
        (
            await apiFetch<DataResponse<unknown>>(statusRoute(id), {
                params: check ? { check: 1 } : undefined,
            })
        ).data
    )

export const nodeQueries = {
    all: () => ['admin', 'nodes'] as const,
    lists: () => [...nodeQueries.all(), 'list'] as const,
    list: (params: NodeQueryParams) =>
        queryOptions({
            queryKey: [...nodeQueries.lists(), params] as const,
            queryFn: () => getNodes(params),
            placeholderData: keepPreviousData,
        }),
    details: () => [...nodeQueries.all(), 'detail'] as const,
    detail: (id: number | null | undefined) =>
        queryOptions({
            queryKey: [...nodeQueries.details(), id] as const,
            queryFn: () => getNode(id as number),
            enabled: typeof id === 'number',
        }),
    /**
     * Live status, straight from PVE — the one read path that still talks to a
     * node per request, because `/cluster/resources` (what the poller uses) does
     * not carry the CPU model, kernel, boot mode or PVE version this endpoint
     * does.
     *
     * `enabled` is how the caller declines to make that call. A node the poller
     * has already recorded as `unreachable` will not answer, and asking anyway
     * costs the full connect timeout every 30s to rediscover a fact already
     * stored on the row.
     */
    status: (id: number | null | undefined, enabled = true) =>
        queryOptions({
            queryKey: [...nodeQueries.details(), id, 'status'] as const,
            queryFn: () => getNodeStatus(id as number),
            enabled: typeof id === 'number' && enabled,
            refetchInterval: pollUntilNotFound(30_000),
            // An unreachable node is a settled answer, not a blip: the endpoint
            // has already classified why. Retrying a 503 three times with
            // backoff only holds the cards on skeletons for seconds before
            // showing the same cause, and the refetch interval covers recovery.
            retry: false,
        }),
}

const getNodeTags = async (): Promise<string[]> =>
    (await apiFetch<DataResponse<string[]>>(tagsRoute())).data

/** Every tag in use across nodes, for suggesting one while tagging. */
export const nodeTagsQuery = queryOptions({
    queryKey: [...nodeQueries.all(), 'tags'] as const,
    queryFn: getNodeTags,
})

export const useNodeTags = () =>
    useQuery({ ...nodeTagsQuery, enabled: useAdminPermission('nodes.read') })

/** How many nodes have an update for each. */
export type NodeUpdateCounts = Record<App.Enums.Node.NodeUpdateKind, number>

const getNodeUpdateCounts = async (): Promise<NodeUpdateCounts> =>
    (
        await apiFetch<DataResponse<NodeUpdateCounts>>(updatesRoute(), {
            keepNames: true,
        })
    ).data

export const nodeUpdateCountsQuery = queryOptions({
    queryKey: [...nodeQueries.all(), 'updates'] as const,
    queryFn: getNodeUpdateCounts,
})

export const useNodeUpdateCounts = () => useQuery(nodeUpdateCountsQuery)

export const useNodes = (params: NodeQueryParams) =>
    useQuery(nodeQueries.list(params))

/**
 * How many nodes have every one of the tags, or undefined until that is known.
 * The API counts them, since there can be more nodes than a page holds.
 */
export const useTaggedNodeCount = (tags: string[]): number | undefined => {
    const [asked] = useDebouncedValue(tags, 300)
    const { data } = useQuery({
        ...nodeQueries.list({ page: 1, perPage: 1, filters: { tags: asked } }),
        enabled: asked.length > 0,
    })

    return data?.pagination.total
}

/** Loads the node before its page renders, so a 404 can become the not-found page. */
export const preloadNode = (id: number) =>
    queryClient.ensureQueryData(nodeQueries.detail(id))

/**
 * `live` keeps asking for the recorded status while the page is open, more
 * often while the node is down, so a page left open shows an outage and its
 * end. One caller per page sets it.
 */
export const useNode = (id?: number | null, { live = false } = {}) => {
    const params = useParams({ strict: false }) as { nodeId?: number }
    const nodeId = id ?? params.nodeId

    return useQuery({
        ...nodeQueries.detail(nodeId),
        refetchInterval: query =>
            live &&
            pollUntilNotFound(
                query.state.data?.status === 'online' ? 30_000 : 10_000
            )(query),
    })
}

export const useNodeStatus = (id?: number | null, enabled = true) => {
    const params = useParams({ strict: false }) as { nodeId?: number }
    const nodeId = id ?? params.nodeId

    return useQuery(nodeQueries.status(nodeId, enabled))
}

/** Asks the node now, for an admin who has just fixed it. */
export const useCheckNode = (id: number) =>
    useMutation({
        mutationFn: () => getNodeStatus(id, true),
        onSuccess: status => {
            queryClient.setQueryData(nodeQueries.status(id).queryKey, status)
            // What the next poll records. It was queued with the answer.
            queryClient.setQueryData(nodeQueries.detail(id).queryKey, node =>
                node && node.status !== 'online'
                    ? {
                          ...node,
                          status: 'online' as const,
                          statusCode: null,
                          statusMessage: null,
                      }
                    : node
            )
        },
        onSettled: () =>
            queryClient.invalidateQueries({
                queryKey: ['admin', 'nodes', 'connectivity', id],
            }),
    })

const patchRoute = NodeController.patch['/api/admin/nodes/{node}']

/** Whether new servers go on the node. Everything else about it stays as it is. */
export const useSetAcceptingServers = (id: number) =>
    useMutation({
        mutationFn: (isAcceptingServers: boolean) =>
            apiFetch(patchRoute(id), {
                body: { is_accepting_servers: isAcceptingServers },
            }),
        onSuccess: (_, isAcceptingServers) => {
            queryClient.setQueryData(
                nodeQueries.detail(id).queryKey,
                node => node && { ...node, isAcceptingServers }
            )

            return queryClient.invalidateQueries({
                queryKey: nodeQueries.lists(),
            })
        },
    })

export const updateNode = async (
    id: number,
    payload: z.infer<typeof nodeUpdateSchema>
): Promise<Node> => {
    const {
        displayName,
        tags,
        fqdn,
        name,
        shouldVerifyTls,
        socketCount,
        coreCount,
        cpuCount,
        memory,
        memoryOverallocate,
        cpuOverallocate,
        isAcceptingServers,
        nameservers,
    } = payload

    const body: Record<string, unknown> = {
        display_name: displayName,
        tags,
        fqdn,
        name,
        should_verify_tls: shouldVerifyTls,
        socket_count: socketCount,
        core_count: coreCount,
        cpu_count: cpuCount,
        memory,
        memory_overallocate: memoryOverallocate,
        cpu_overallocate: cpuOverallocate,
        is_accepting_servers: isAcceptingServers,
        nameservers: parseNameservers(nameservers),
        // Always sent: null is meaningful here (it clears the override back to
        // "inherit").
        overage_penalty: overagePenaltyPayload(payload),
    }

    const res = await apiFetch<DataResponse<Node>>(updateRoute(id), { body })

    return res.data
}

const connectionTestSchema = nodeSchema.pick({
    name: true,
    fqdn: true,
    shouldVerifyTls: true,
})

export type ConnectionTestInput = z.input<typeof connectionTestSchema>
export type ConnectionTestForm = ConnectionTestInput &
    Pick<
        z.input<typeof nodeSchema>,
        'socketCount' | 'coreCount' | 'cpuCount' | 'memory'
    >

/**
 * Tests the form's address and name against the saved node, through its
 * agent, without saving them.
 */
export const testConnection = async (
    nodeId: number,
    { name, fqdn, shouldVerifyTls }: ConnectionTestInput
) => {
    const { data } = await apiFetch<DataResponse<unknown>>(
        testConnectionRoute(nodeId),
        {
            body: {
                name,
                fqdn,
                should_verify_tls: shouldVerifyTls,
            },
        }
    )

    return rawDataToConnectionResult(data)
}

const approveClusterCaRoute =
    NodeController.approveClusterCa[
        '/api/admin/nodes/{node}/cluster-ca/approve'
    ]

/** Trusts the cluster CA held for a node, one the panel couldn't verify. */
export const useApproveClusterCa = () =>
    useMutation({
        mutationFn: (nodeId: number) => apiFetch(approveClusterCaRoute(nodeId)),
        onSuccess: () =>
            queryClient.invalidateQueries({ queryKey: nodeQueries.all() }),
    })

const enableClusterFirewallRoute =
    ClusterController.enableFirewall[
        '/api/admin/clusters/{cluster}/firewall/enable'
    ]

/**
 * Turns on Proxmox's datacenter firewall for a node's cluster, after the
 * admin approved what it changes. It runs as a job; the node shows it running.
 */
export const useEnableClusterFirewall = () =>
    useMutation({
        mutationFn: (clusterId: number) =>
            apiFetch(enableClusterFirewallRoute(clusterId)),
        onSuccess: () =>
            queryClient.invalidateQueries({ queryKey: nodeQueries.all() }),
    })

const unflagClusterRoute =
    ClusterController.unflag['/api/admin/clusters/{cluster}/unflag']

/**
 * Clears the cluster identity tripwire (see ClusterIdentityService server-side)
 * once the operator has confirmed which cluster the row really is. Every node
 * in the scope carries the flag, so the whole node cache is invalidated.
 */
export const useUnflagCluster = () =>
    useMutation({
        mutationFn: (clusterId: number) =>
            apiFetch(unflagClusterRoute(clusterId)),
        onSuccess: () =>
            queryClient.invalidateQueries({ queryKey: nodeQueries.all() }),
    })
