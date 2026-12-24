import { nodeQueries } from '@/features/nodes/api.ts'
import NodeConnectivityController from '@/wayfinder/actions/App/Http/Controllers/Admin/Nodes/NodeConnectivityController'
import { queryOptions, useMutation, useQuery } from '@tanstack/react-query'
import { z } from 'zod'

import { type DataResponse, apiFetch } from '@/lib/api'
import { pollUntilNotFound, queryClient } from '@/lib/query-client.ts'

export type NodeConnectivity = App.Data.Node.Connectivity.NodeConnectivityData
export type ConnectivityRow = App.Data.Node.Connectivity.ConnectivityRowData
export type ConnectivityPath = App.Enums.Node.ConnectivityPath
export type ConnectivityState = App.Enums.Node.ConnectivityState

/*
 * Served under both /api/admin and /api/application, so Wayfinder emits
 * URI-keyed dicts: the admin URI is named explicitly.
 */
const showRoute =
    NodeConnectivityController.show['/api/admin/nodes/{node}/connectivity']
const updateRoute =
    NodeConnectivityController.update['/api/admin/nodes/{node}/connectivity']
const retryRoute =
    NodeConnectivityController.retry[
        '/api/admin/nodes/{node}/connectivity/retry'
    ]

export const connectivityQueries = {
    all: () => ['admin', 'nodes', 'connectivity'] as const,
    detail: (nodeId: number) =>
        queryOptions({
            queryKey: [...connectivityQueries.all(), nodeId] as const,
            queryFn: async () =>
                (
                    await apiFetch<DataResponse<NodeConnectivity>>(
                        showRoute(nodeId)
                    )
                ).data,
            // The panel-to-agent row is a live check, so it is asked again
            // while the page is open rather than shown once and trusted.
            refetchInterval: pollUntilNotFound(30_000),
        }),
}

export const useNodeConnectivity = (nodeId: number) =>
    useQuery(connectivityQueries.detail(nodeId))

/** An empty field means "use the default", which the panel stores as null. */
const override = z.union([z.url(), z.literal('')])

export const agentUrlSchema = z.object({ agentPublicUrl: override })
export const panelUrlSchema = z.object({ agentPanelUrlOverride: override })
export const relaySchema = z.object({ relayId: z.string() })

export type ConnectivityUpdate = {
    agentPublicUrl?: string
    agentPanelUrlOverride?: string
    /** `default` clears the node's own relay so the panel-wide default applies. */
    relayId?: string
}

const payload = ({
    agentPublicUrl,
    agentPanelUrlOverride,
    relayId,
}: ConnectivityUpdate) => {
    const body: Record<string, unknown> = {}

    if (agentPublicUrl !== undefined) {
        body.agent_public_url = agentPublicUrl || null
    }

    if (agentPanelUrlOverride !== undefined) {
        body.agent_panel_url_override = agentPanelUrlOverride || null
    }

    if (relayId !== undefined) {
        body.relay_id = relayId === 'default' ? null : Number(relayId)
    }

    return body
}

export const useUpdateNodeConnectivity = (nodeId: number) =>
    useMutation({
        mutationFn: async (update: ConnectivityUpdate) =>
            (
                await apiFetch<DataResponse<NodeConnectivity>>(
                    updateRoute(nodeId),
                    { body: payload(update) }
                )
            ).data,
        onSuccess: data => {
            queryClient.setQueryData(
                connectivityQueries.detail(nodeId).queryKey,
                data
            )
            // The node record carries the relay too.
            void queryClient.invalidateQueries({
                queryKey: nodeQueries.details(),
            })
        },
    })

/** Asks the agent to try the panel's address and settings again. */
export const useRetryNodeConnectivity = (nodeId: number) =>
    useMutation({
        mutationFn: async () =>
            (await apiFetch<DataResponse<NodeConnectivity>>(retryRoute(nodeId)))
                .data,
        onSuccess: data =>
            queryClient.setQueryData(
                connectivityQueries.detail(nodeId).queryKey,
                data
            ),
    })
