import SettingsController from '@/wayfinder/actions/App/Http/Controllers/Client/Servers/SettingsController'
import { queryOptions, useQuery } from '@tanstack/react-query'

import { type DataResponse, apiFetch } from '@/lib/api'

export type ServerMedia = App.Data.Server.LibraryISOData
export type MountedMedia = App.Data.Server.MountedMediaData
export type MediaMountState = App.Enums.Server.MediaMountState

/**
 * How often to look whether the node is done downloading an ISO, or the server
 * has been restarted and has it now.
 */
const WAITING_REFETCH = 3_000

const waitingRefetch = (media: { state: MediaMountState | null }[] = []) =>
    media.some(({ state }) => state === 'copying' || state === 'at_restart')
        ? WAITING_REFETCH
        : false

export const getMedia = async (uuid: string): Promise<ServerMedia[]> =>
    (
        await apiFetch<DataResponse<ServerMedia[]>>(
            SettingsController.getMedia(uuid)
        )
    ).data

/** The ISOs in the server's drives, also ones the library doesn't have any more. */
export const getMountedMedia = async (
    uuid: string
): Promise<MountedMedia[]> => {
    const { data } = await apiFetch<DataResponse<MountedMedia[]>>(
        SettingsController.getMountedMedia(uuid)
    )

    return data
}

export const mountMedia = async (
    uuid: string,
    isoUuid: string,
    /** Restart the server from it, or start it if it's off. */
    { restart = false }: { restart?: boolean } = {}
): Promise<MediaMountState> => {
    const { data } = await apiFetch<
        DataResponse<App.Data.Server.MediaMountData>
    >(SettingsController.mountMedia([uuid, isoUuid]), { body: { restart } })

    return data.state
}

export const unmountMedia = async (
    uuid: string,
    isoUuid: string
): Promise<void> => {
    await apiFetch(SettingsController.unmountMedia([uuid, isoUuid]))
}

export const ejectMedia = async (
    uuid: string,
    drive: string
): Promise<void> => {
    await apiFetch(SettingsController.ejectMedia([uuid, drive]))
}

export const mediaQueries = {
    all: (uuid: string) => ['servers', uuid, 'media'] as const,
    list: (uuid: string) =>
        queryOptions({
            queryKey: [...mediaQueries.all(uuid), 'library'] as const,
            queryFn: () => getMedia(uuid),
        }),
    mounted: (uuid: string) =>
        queryOptions({
            queryKey: [...mediaQueries.all(uuid), 'mounted'] as const,
            queryFn: () => getMountedMedia(uuid),
        }),
}

export const useMedia = (uuid: string) =>
    useQuery({
        ...mediaQueries.list(uuid),
        refetchInterval: ({ state }) => waitingRefetch(state.data),
    })

export const useMountedMedia = (uuid: string, { enabled = true } = {}) =>
    useQuery({
        ...mediaQueries.mounted(uuid),
        enabled,
        refetchInterval: ({ state }) => waitingRefetch(state.data),
    })
