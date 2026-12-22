import NodeVmidController from '@/wayfinder/actions/App/Http/Controllers/Admin/Nodes/NodeVmidController'
import { t } from '@lingui/core/macro'
import { queryOptions, useMutation, useQuery } from '@tanstack/react-query'
import { z } from 'zod'

import { type DataResponse, apiFetch } from '@/lib/api'
import { queryClient } from '@/lib/query-client.ts'

export type NodeVmids = App.Data.Node.NodeVmidsData

/*
 * Served under both /api/admin and /api/application, so Wayfinder emits
 * URI-keyed dicts: the admin URI is named explicitly.
 */
const showRoute = NodeVmidController.show['/api/admin/nodes/{node}/vmids']
const updateRoute = NodeVmidController.update['/api/admin/nodes/{node}/vmids']

export const vmidQueries = {
    all: () => ['admin', 'nodes', 'vmids'] as const,
    detail: (nodeId: number) =>
        queryOptions({
            queryKey: [...vmidQueries.all(), nodeId] as const,
            queryFn: async () =>
                (await apiFetch<DataResponse<NodeVmids>>(showRoute(nodeId)))
                    .data,
        }),
}

export const useNodeVmids = (nodeId: number) =>
    useQuery(vmidQueries.detail(nodeId))

/** Proxmox's own bounds on a VMID. */
const MIN = 100
const MAX = 999_999_999

/** An empty field leaves that end open. */
const bound = z.union([
    z.literal(''),
    z.coerce
        .number()
        .int({ error: () => t`Whole numbers only` })
        .min(MIN, { error: () => t`At least ${MIN}` })
        .max(MAX, { error: () => t`At most ${MAX}` }),
])

export const vmidRangeSchema = z
    .object({ rangeStart: bound, rangeEnd: bound })
    .refine(
        ({ rangeStart, rangeEnd }) =>
            rangeStart === '' || rangeEnd === '' || rangeStart <= rangeEnd,
        { error: () => t`Ends before it starts`, path: ['rangeEnd'] }
    )

export const useUpdateNodeVmids = (nodeId: number) =>
    useMutation({
        mutationFn: async ({
            rangeStart,
            rangeEnd,
        }: z.infer<typeof vmidRangeSchema>) =>
            (
                await apiFetch<DataResponse<NodeVmids>>(updateRoute(nodeId), {
                    body: {
                        range_start: rangeStart === '' ? null : rangeStart,
                        range_end: rangeEnd === '' ? null : rangeEnd,
                    },
                })
            ).data,
        onSuccess: data => {
            // Every node in the scope shows the same range.
            void queryClient.invalidateQueries({ queryKey: vmidQueries.all() })
            queryClient.setQueryData(vmidQueries.detail(nodeId).queryKey, data)
        },
    })
