import { settlePowerAction } from '@/features/servers/power-state.ts'
import { serverKey } from '@/features/servers/server-key.ts'
import { rawDataToServerResources } from '@/features/servers/transforms'
import type { Deployment, DeploymentStep } from '@/features/servers/types'
import { Address } from '@/types/address.ts'
import type { ImageDefinition } from '@/types/image'
import { ImageGroup } from '@/types/image.ts'
import type {
    Server,
    ServerResources,
    ServerStateData,
    ServerTimepointData,
} from '@/types/server'
import {
    NODE_UNREACHABLE,
    getApiErrorCode,
    isConflictError,
    isNotFoundError,
} from '@/utils/http.ts'
import { hostname, serverPassword } from '@/utils/validation.ts'
import AddressChangeController from '@/wayfinder/actions/App/Http/Controllers/Client/Servers/AddressChangeController'
import AddressController from '@/wayfinder/actions/App/Http/Controllers/Client/Servers/AddressController'
import ResourceController from '@/wayfinder/actions/App/Http/Controllers/Client/Servers/ResourceController'
import ServerController from '@/wayfinder/actions/App/Http/Controllers/Client/Servers/ServerController'
import SettingsController from '@/wayfinder/actions/App/Http/Controllers/Client/Servers/SettingsController'
import StatisticController from '@/wayfinder/actions/App/Http/Controllers/Client/Servers/StatisticController'
import { t } from '@lingui/core/macro'
import {
    type UseQueryOptions,
    queryOptions,
    useMutation,
    useQuery,
} from '@tanstack/react-query'
import { useParams } from '@tanstack/react-router'
import { useEffect, useState } from 'react'
import { z } from 'zod'

import { type DataResponse, apiFetch } from '@/lib/api'
import { pollUntilNotFound, queryClient } from '@/lib/query-client.ts'
import { rawDataToAddress } from '@/lib/transformers/address.ts'
import { rawDataToImageGroup } from '@/lib/transformers/image.ts'
import {
    rawDataToServer,
    rawDataToServerStateData,
    rawDataToServerTimepointData,
} from '@/lib/transformers/server.ts'

export type TimeRange = 'hour' | 'day' | 'week' | 'month' | 'year'
export type ConsolidatorFn = 'AVERAGE' | 'MAX'
export type PowerAction = 'start' | 'shutdown' | 'kill' | 'restart'

export interface ReinstallServerRequest {
    imageUuid: string
    /** Null for the newest build, which is what nearly everyone wants. */
    imageVersionUuid?: string | null
    accountPassword?: string
    sshKeys?: string[]
    shouldStartOnCompletion?: boolean
    /** By field key, for the image's provisioners. */
    provisionerFields?: Record<string, string | undefined>
}

/**
 * `imageGroupUuid` is not sent — the API only takes the image — but it
 * lives in the form so the group choice is validated and can drive which
 * versions are offered.
 */
export const reinstallServerSchema = z
    .object({
        imageGroupUuid: z
            .string()
            .min(1, { error: () => t`Select an operating system` }),
        imageUuid: z.string().min(1, { error: () => t`Select a version` }),
        /** A build uuid, or NEWEST_BUILD (see BuildField). */
        imageVersionUuid: z.string(),
        accountPassword: z.string(),
        accountPasswordConfirmation: z.string(),
        /** Public keys for a first install. With one, the password can be left out. */
        sshKeys: z.array(z.string()),
        shouldStartOnCompletion: z.boolean(),
        provisionerFields: z.record(z.string(), z.string().optional()),
    })
    .superRefine((data, context) => {
        const { accountPassword, accountPasswordConfirmation, sshKeys } = data
        const isLeftOut = accountPassword === '' && sshKeys.length > 0

        const problem = isLeftOut
            ? undefined
            : serverPassword().safeParse(accountPassword).error?.issues[0]
        if (problem) {
            context.addIssue({
                code: 'custom',
                path: ['accountPassword'],
                message: problem.message,
            })
        }

        if (accountPassword !== accountPasswordConfirmation) {
            context.addIssue({
                code: 'custom',
                path: ['accountPasswordConfirmation'],
                message: accountPasswordConfirmation
                    ? t`Passwords don't match`
                    : t`Confirm the password`,
            })
        }
    })

export type ReinstallServerInput = z.infer<typeof reinstallServerSchema>

export const getServer = async (uuid: string): Promise<Server> => {
    const { data } = await apiFetch<DataResponse<any>>(
        ServerController.show(uuid)
    )

    // The client show endpoint doesn't load the node relation, so the shared
    // transformer's `node` branch resolves to undefined on its own — this was a
    // verbatim second copy of it, and every new server field had to be added twice.
    return rawDataToServer(data)
}

export const getState = async (uuid: string): Promise<ServerStateData> => {
    const { data } = await apiFetch<DataResponse<any>>(
        ServerController.getState(uuid)
    )

    return settlePowerAction(rawDataToServerStateData(data))
}

export const getServerResources = async (
    uuid: string
): Promise<ServerResources> => {
    const { data } = await apiFetch<DataResponse<any>>(ResourceController(uuid))

    return rawDataToServerResources(data)
}

export const getStatistics = async (
    uuid: string,
    from: TimeRange,
    consolidator: ConsolidatorFn = 'AVERAGE'
): Promise<ServerTimepointData[]> => {
    const { data } = await apiFetch<DataResponse<any[]>>(
        StatisticController(uuid),
        { params: { from, consolidator } }
    )

    return data.map(rawDataToServerTimepointData)
}

export const getAddresses = async (uuid: string): Promise<Address[]> => {
    const { data } = await apiFetch<DataResponse<any[]>>(
        AddressController(uuid)
    )

    return data.map(rawDataToAddress)
}

/**
 * A deployment as the client and admin endpoints both send it. Null for the
 * 204 (empty body) they answer when there is none, which apiFetch surfaces as
 * a falsy body rather than a status code.
 */
export const rawDataToDeployment = (
    raw: DataResponse<any> | ''
): Deployment | null => {
    if (!raw || typeof raw !== 'object') {
        return null
    }

    const data = raw.data

    const steps: DeploymentStep[] = (data.steps?.data ?? data.steps ?? []).map(
        (step: any) => ({
            id: step.id,
            name: step.name,
            status: step.status,
            // DeploymentStepData sends both of these; dropping them here is
            // what kept `progressMode === 'determinate'` from ever being true,
            // so the one step that reports real byte progress (clone) drew no
            // bar at all. `sequence` is the step order the backend assigned.
            progressMode: step.progressMode,
            sequence: step.sequence,
            progressCurrent: step.progressCurrent,
            progressTotal: step.progressTotal,
            startedAt: step.startedAt ? new Date(step.startedAt) : null,
            completedAt: step.completedAt ? new Date(step.completedAt) : null,
            errorCode: step.errorCode,
            errorReason: step.errorReason,
            errorMessage: step.errorMessage,
            wait: step.wait
                ? { ...step.wait, since: new Date(step.wait.since) }
                : null,
        })
    )

    const imageData = data.image?.data ?? data.image

    return {
        id: data.id,
        serverId: data.serverId,
        imageDefinitionId: data.imageDefinitionId,
        imageVersionId: data.imageVersionId,
        status: data.status,
        type: data.type,
        shouldStartOnCompletion: data.shouldStartOnCompletion,
        requestedAt: new Date(data.requestedAt),
        completedAt: data.completedAt ? new Date(data.completedAt) : null,
        isCancelable: data.isCancelable ?? false,
        isCanceling: data.isCanceling ?? false,
        image: imageData ? (imageData as ImageDefinition) : undefined,
        steps,
        settings: data.settings ?? null,
        backupName: data.backupName ?? null,
    }
}

export const getServerDeployment = async (
    uuid: string
): Promise<Deployment | null> =>
    rawDataToDeployment(
        await apiFetch<DataResponse<any> | ''>(
            ServerController.getDeployment(uuid)
        )
    )

/** Puts away the notice that a move changed the server's addresses. */
export const useDismissAddressChange = (uuid: string) =>
    useMutation({
        mutationFn: () => apiFetch(AddressChangeController.destroy(uuid)),
        onSuccess: () =>
            queryClient.setQueryData<Server>(
                serverQueries.detail(uuid).queryKey,
                server => server && { ...server, addressChange: null }
            ),
    })

export const serverQueries = {
    all: (uuid: string) => ['server', serverKey(uuid)] as const,
    detail: (uuid: string) =>
        queryOptions({
            queryKey: serverQueries.all(uuid),
            queryFn: () => getServer(uuid),
        }),
    resources: (uuid: string) =>
        queryOptions({
            queryKey: [...serverQueries.all(uuid), 'resources'] as const,
            queryFn: () => getServerResources(uuid),
            refetchInterval: pollUntilNotFound(60_000),
        }),
    deployment: (uuid: string) =>
        queryOptions({
            queryKey: [...serverQueries.all(uuid), 'deployment'] as const,
            queryFn: () => getServerDeployment(uuid),
        }),
    addresses: (uuid: string) =>
        queryOptions({
            queryKey: [...serverQueries.all(uuid), 'addresses'] as const,
            queryFn: () => getAddresses(uuid),
        }),
    state: (uuid: string) =>
        queryOptions({
            queryKey: [...serverQueries.all(uuid), 'state'] as const,
            queryFn: () => getState(uuid),
            // Every 2s, as the admin overview polls the same endpoint. This
            // was 50ms: the old SWR hook's `refreshInterval: 50` was held to
            // one request per 2s by SWR's deduping, which React Query lacks.
            refetchInterval: pollUntilNotFound(2_000),
        }),
    statistics: (
        uuid: string,
        from: TimeRange,
        consolidator: ConsolidatorFn = 'AVERAGE'
    ) =>
        queryOptions({
            queryKey: [
                ...serverQueries.all(uuid),
                'statistics',
                from,
                consolidator,
            ] as const,
            queryFn: () => getStatistics(uuid, from, consolidator),
        }),
    imageGroups: (uuid: string | undefined) =>
        queryOptions({
            queryKey: ['server', serverKey(uuid), 'image-groups'] as const,
            queryFn: async (): Promise<ImageGroup[]> => {
                const { data } = await apiFetch<DataResponse<any[]>>(
                    SettingsController.getImageGroups(uuid!)
                )
                return data.map(rawDataToImageGroup)
            },
            enabled: !!uuid,
        }),
    /** What a rebuild would erase. Asks the node, so it takes a moment. */
    rebuildPreview: (uuid: string) =>
        queryOptions({
            queryKey: [...serverQueries.all(uuid), 'rebuild-preview'] as const,
            queryFn: async () =>
                (
                    await apiFetch<
                        DataResponse<App.Data.Server.RebuildPreviewData>
                    >(SettingsController.previewReinstall(uuid))
                ).data,
        }),
}

/** Loads the server before its page renders, so a 404 can become the not-found page. */
export const preloadServer = (uuid: string) =>
    queryClient.ensureQueryData(serverQueries.detail(uuid))

export const useServer = (
    uuid?: string,
    options?: Partial<UseQueryOptions<Server>>
) => {
    const params = useParams({ strict: false }) as { serverUuid: string }
    const serverUuid = uuid ?? params.serverUuid

    return useQuery({
        ...serverQueries.detail(serverUuid),
        ...options,
    } as UseQueryOptions<Server>)
}

/**
 * Live guest state, plus `isUnknown` — "we have asked and cannot answer".
 *
 * Consumers must not key an error state off `isError` here. This query polls,
 * and a refetch of a query that has never succeeded puts it back to pending
 * and restarts the retry cycle, so `isError` is only true between one cycle
 * failing and the next beginning. A tile keyed on it flickers skeleton →
 * Unknown → skeleton. When this polled every 50ms the window was too short to
 * paint at all: the four overview tiles sat on their loading skeleton
 * *forever* against an unreachable node, which reads as "still loading" for
 * something that is never going to arrive.
 *
 * So the failure is latched. It clears on the first success, so a node that
 * comes back repaints on its own. A node known to be unreachable is unknown
 * even with an earlier reading, which would otherwise stay on screen as if the
 * server were still in it.
 *
 * A 409 means the server was suspended or left Ready, and a 404 that it's gone
 * or no longer shared. The page is chosen from the server record, so it is
 * read again then rather than at its next poll.
 */
export const useServerState = (uuid?: string) => {
    const params = useParams({ strict: false }) as { serverUuid: string }
    const serverUuid = uuid ?? params.serverUuid

    const query = useQuery(serverQueries.state(serverUuid))
    const [hasFailed, setHasFailed] = useState(false)

    useEffect(() => {
        if (query.isError) setHasFailed(true)
        if (query.isSuccess) setHasFailed(false)
    }, [query.isError, query.isSuccess])

    const isUnavailable =
        isNotFoundError(query.error) || isConflictError(query.error)

    useEffect(() => {
        if (!isUnavailable) return

        void queryClient.invalidateQueries({
            queryKey: serverQueries.detail(serverUuid).queryKey,
            exact: true,
        })
    }, [isUnavailable, serverUuid])

    return {
        ...query,
        isUnknown:
            (hasFailed && query.data === undefined) ||
            getApiErrorCode(query.error) === NODE_UNREACHABLE,
    }
}

export const useServerResources = (uuid?: string) => {
    const params = useParams({ strict: false }) as { serverUuid: string }
    const serverUuid = uuid ?? params.serverUuid

    return useQuery(serverQueries.resources(serverUuid))
}

export const useAddresses = (uuid?: string) => {
    const params = useParams({ strict: false }) as { serverUuid: string }
    const serverUuid = uuid ?? params.serverUuid

    return useQuery(serverQueries.addresses(serverUuid))
}

export const useImageGroups = (uuid?: string) =>
    useQuery(serverQueries.imageGroups(uuid))

export const useServerDeployment = (
    uuid?: string,
    options?: Partial<UseQueryOptions<Deployment | null>>
) => {
    const params = useParams({ strict: false }) as { serverUuid: string }
    const serverUuid = uuid ?? params.serverUuid

    return useQuery({
        ...serverQueries.deployment(serverUuid),
        ...options,
    } as UseQueryOptions<Deployment | null>)
}

export const sendPowerCommand = async (
    uuid: string,
    command: PowerAction | 'reset'
): Promise<void> => {
    await apiFetch(ServerController.sendPowerCommand(uuid), {
        body: { command },
    })

    // Picks up `pendingPowerAction` now rather than at the next poll, so the
    // buttons stay busy and the progress toast opens straight away.
    await queryClient.invalidateQueries({
        queryKey: serverQueries.state(uuid).queryKey,
    })
}

export const reinstallServer = async (
    uuid: string,
    data: ReinstallServerRequest
): Promise<void> => {
    await apiFetch(SettingsController.reinstall(uuid), {
        body: {
            image_uuid: data.imageUuid,
            image_version_uuid: data.imageVersionUuid ?? null,
            account_password: data.accountPassword || null,
            // Left out, the server keeps the keys it has.
            ssh_keys: data.sshKeys,
            should_start_on_completion: data.shouldStartOnCompletion,
            provisioner_fields: data.provisionerFields,
        },
    })

    // The progress screen would open on the run before this one.
    queryClient.removeQueries({
        queryKey: serverQueries.deployment(uuid).queryKey,
    })
}

/** Only while its image downloads. The server keeps the system it has. */
export const cancelReinstall = async (uuid: string): Promise<void> => {
    await apiFetch(SettingsController.cancelReinstall(uuid))
}

export const renameServerSchema = z.object({
    name: z
        .string()
        .trim()
        .min(1, { error: () => t`Required` })
        .max(40, { error: () => t`Must be at most 40 characters` }),
    hostname: hostname(
        z
            .string()
            .trim()
            .min(1, { error: () => t`Required` })
            .max(191, { error: () => t`Must be at most 191 characters` })
    ),
})

export const renameServer = async (
    uuid: string,
    data: z.infer<typeof renameServerSchema>
): Promise<void> => {
    await apiFetch(SettingsController.rename(uuid), { body: data })
}
