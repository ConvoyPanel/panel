import { getApiErrorMessage } from '@/utils/http.ts'
import UpdateNoticeController from '@/wayfinder/actions/App/Http/Controllers/Admin/UpdateNoticeController'
import VersionController from '@/wayfinder/actions/App/Http/Controllers/Admin/VersionController'
import { t } from '@lingui/core/macro'
import {
    queryOptions,
    useMutation,
    useQuery,
    useQueryClient,
} from '@tanstack/react-query'

import { type DataResponse, apiFetch } from '@/lib/api'

import { toast } from '@/components/ui/Toast'

export type UpdateStatus = App.Data.Admin.UpdateStatusData
export type UpdateNotice = App.Data.Admin.UpdateNoticeData

// Served under both the panel (`/api/admin`) and Application (`/api/application`)
// prefixes, so Wayfinder emits URI-keyed dictionaries — reference the admin one.
const showRoute = VersionController.show['/api/admin/version']
const checkRoute = VersionController.check['/api/admin/version/check']
const noticesRoute =
    UpdateNoticeController.index['/api/admin/overview/update-notices']
const dismissRoute =
    UpdateNoticeController.dismiss['/api/admin/overview/update-notices/dismiss']

const getUpdateStatus = async (): Promise<UpdateStatus> =>
    (await apiFetch<DataResponse<UpdateStatus>>(showRoute())).data

const getUpdateNotices = async (): Promise<UpdateNotice[]> =>
    (await apiFetch<DataResponse<UpdateNotice[]>>(noticesRoute())).data

export const updateQueries = {
    all: () => ['admin', 'updates'] as const,

    status: () =>
        queryOptions({
            queryKey: [...updateQueries.all(), 'status'] as const,
            queryFn: getUpdateStatus,
            // The answer changes when a release is cut, not by the minute, and
            // the endpoint only ever serves what the hourly check wrote. Poll
            // rarely; the Settings screen has an explicit refresh for the rest.
            staleTime: 5 * 60_000,
        }),

    /** What the dashboard tells this admin about, less what they dismissed. */
    notices: () =>
        queryOptions({
            queryKey: [...updateQueries.all(), 'notices'] as const,
            queryFn: getUpdateNotices,
        }),
}

export const useUpdateStatus = () => useQuery(updateQueries.status())

export const useUpdateNotices = () => useQuery(updateQueries.notices())

/** Hides a notice for this admin until there is a newer version. */
export const useDismissUpdateNotice = () => {
    const client = useQueryClient()
    const { queryKey } = updateQueries.notices()
    const mutationKey = [...updateQueries.all(), 'dismiss']

    return useMutation({
        mutationKey,
        mutationFn: ({ kind, version, nodes }: UpdateNotice) =>
            apiFetch<void>(dismissRoute(), {
                body: { kind, version, nodes: nodes.map(({ id }) => id) },
            }),
        // The row goes on the click, and comes back if the panel refuses.
        onMutate: async notice => {
            await client.cancelQueries({ queryKey })
            client.setQueryData(queryKey, notices =>
                notices?.filter(
                    ({ kind, version }) =>
                        kind !== notice.kind || version !== notice.version
                )
            )
        },
        onError: error =>
            toast.add({
                title: getApiErrorMessage(
                    error,
                    t`Couldn't dismiss the notice`
                ),
                type: 'error',
            }),
        // Not while another one is on its way, or its row would come back
        // until that one has arrived too.
        onSettled: () =>
            client.isMutating({ mutationKey }) > 1
                ? undefined
                : client.invalidateQueries({ queryKey }),
    })
}

/** Checks now instead of waiting for the next scheduled pass. */
export const checkForUpdates = async (): Promise<UpdateStatus> =>
    (await apiFetch<DataResponse<UpdateStatus>>(checkRoute())).data
