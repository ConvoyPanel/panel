import { refreshListsOncePowered } from '@/features/servers/admin/api.ts'
import { settlePowerAction } from '@/features/servers/power-state.ts'
import ServerController from '@/wayfinder/actions/App/Http/Controllers/Admin/ServerController'
import {
    queryOptions,
    useMutation,
    useQueryClient,
} from '@tanstack/react-query'

import { type DataResponse, apiFetch } from '@/lib/api'

export type ServerStateData = App.Data.Server.Proxmox.ServerStateData

export type PowerAction = 'start' | 'resume' | 'shutdown' | 'kill' | 'restart'

// The admin ServerController is also exposed on the Application (token) API, so
// Wayfinder emits a URI-keyed dictionary rather than a callable — the panel
// uses the /api/admin route.
const getStateRoute =
    ServerController.getState['/api/admin/servers/{server}/state']
const sendPowerCommandRoute =
    ServerController.sendPowerCommand['/api/admin/servers/{server}/power']

export const serverStateQueries = {
    all: (uuid: string) => ['admin', 'servers', uuid, 'state'] as const,

    detail: (uuid: string) =>
        queryOptions({
            queryKey: serverStateQueries.all(uuid),
            queryFn: async () =>
                settlePowerAction(
                    (
                        await apiFetch<DataResponse<ServerStateData>>(
                            getStateRoute(uuid)
                        )
                    ).data
                ),
        }),
}

export const useSendPowerCommand = (uuid: string) => {
    const queryClient = useQueryClient()

    return useMutation({
        mutationFn: (command: PowerAction | 'reset') =>
            apiFetch(sendPowerCommandRoute(uuid), { body: { command } }),
        onSuccess: () => {
            refreshListsOncePowered()

            return queryClient.invalidateQueries({
                queryKey: serverStateQueries.all(uuid),
            })
        },
    })
}
