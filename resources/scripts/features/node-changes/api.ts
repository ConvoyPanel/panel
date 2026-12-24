import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import NodeChangeController from '@/wayfinder/actions/App/Http/Controllers/Admin/NodeChangeController'
import { queryOptions, useMutation, useQuery } from '@tanstack/react-query'

import { type DataResponse, apiFetch } from '@/lib/api'
import { queryClient } from '@/lib/query-client.ts'

export type NodeChangePause = App.Data.Admin.NodeChanges.NodeChangePauseData
export type NodeComparison = App.Data.Admin.NodeChanges.NodeComparisonData
export type ComparedServer = App.Data.Admin.NodeChanges.ComparedServerData
export type ComparedGuest = App.Data.Admin.NodeChanges.ComparedGuestData

// Also exposed on the Application (token) API, so Wayfinder emits dictionaries.
const showRoute = NodeChangeController.show['/api/admin/node-changes']
const comparisonRoute =
    NodeChangeController.comparison['/api/admin/node-changes/comparison']
const resumeRoute =
    NodeChangeController.resume['/api/admin/node-changes/resume']

/**
 * After a backup of the panel is restored, it changes nothing on the nodes
 * until an admin has compared the servers and pressed Continue.
 */
export const nodeChangeQueries = {
    all: () => ['admin', 'node-changes'] as const,

    pause: () =>
        queryOptions({
            queryKey: [...nodeChangeQueries.all(), 'pause'] as const,
            queryFn: async () =>
                (await apiFetch<DataResponse<NodeChangePause>>(showRoute()))
                    .data,
            // A restore signs everybody out, so a pause can't begin while a
            // page is open. It can end, by another admin.
            staleTime: Infinity,
            refetchInterval: ({ state }) =>
                state.data?.isPaused ? 30_000 : false,
        }),

    comparison: () =>
        queryOptions({
            queryKey: [...nodeChangeQueries.all(), 'comparison'] as const,
            queryFn: async () =>
                (
                    await apiFetch<DataResponse<NodeComparison>>(
                        comparisonRoute()
                    )
                ).data,
            staleTime: 0,
        }),
}

export const useNodeChangePause = () =>
    useQuery({
        ...nodeChangeQueries.pause(),
        enabled: useAdminPermission('servers.read'),
    })

/** Polls: the nodes are still being looked at when the page opens. */
export const useNodeComparison = () =>
    useQuery({
        ...nodeChangeQueries.comparison(),
        refetchInterval: 10_000,
        refetchOnWindowFocus: true,
    })

export const useResumeNodeChanges = () =>
    useMutation({
        mutationFn: () => apiFetch(resumeRoute()),
        onSuccess: () => {
            queryClient.setQueryData(nodeChangeQueries.pause().queryKey, {
                isPaused: false,
                pausedAt: null,
                backupMadeAt: null,
            })

            return queryClient.invalidateQueries({ queryKey: ['admin'] })
        },
    })
