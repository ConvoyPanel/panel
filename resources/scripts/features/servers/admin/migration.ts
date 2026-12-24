import { serverQueries } from '@/features/servers/admin/api.ts'
import { settleInTurn } from '@/utils/batches.ts'
import ServerMigrationController from '@/wayfinder/actions/App/Http/Controllers/Admin/ServerMigrationController'
import ServerMigrationQueueController from '@/wayfinder/actions/App/Http/Controllers/Admin/ServerMigrationQueueController'
import { queryOptions, useMutation, useQuery } from '@tanstack/react-query'
import { useEffect, useState } from 'react'

import { type DataResponse, apiFetch } from '@/lib/api'
import { queryClient } from '@/lib/query-client.ts'

export type MigrationPlan = App.Data.Server.Migration.MigrationPlanData
export type MigrationCandidate =
    App.Data.Server.Migration.MigrationCandidateData
export type MigrationPreview = App.Data.Server.Migration.MigrationPreviewData
export type MigrationAddress = App.Data.Server.Migration.MigrationAddressData
export type MigrationStorage = App.Data.Server.Migration.MigrationStorageData
export type MigrationNetwork = App.Data.Server.Migration.MigrationNetworkData
export type MigrationDisposition = App.Enums.Server.MigrationDisposition
export type MigrationTransport = App.Enums.Server.MigrationTransport

// ServerMigrationController is served under both the panel (`/api/admin`) and
// the Application token API (`/api/application`), so Wayfinder emits URI-keyed
// dictionaries instead of callables — the panel references the admin route.
const planRoute =
    ServerMigrationController.index['/api/admin/servers/{server}/migration']
const previewRoute =
    ServerMigrationController.show[
        '/api/admin/servers/{server}/migration/{destination}'
    ]
const cancelRoute =
    ServerMigrationController.cancel['/api/admin/servers/{server}/migration']
const dismissFailureRoute =
    ServerMigrationController.dismissFailure[
        '/api/admin/servers/{server}/migration/failure'
    ]
const migrateRoute =
    ServerMigrationController.store['/api/admin/servers/{server}/migration']

const queueRoute =
    ServerMigrationQueueController.store['/api/admin/servers/migrations']
const leaveQueueRoute =
    ServerMigrationQueueController.destroy['/api/admin/servers/migrations']

/**
 * spatie/laravel-data wraps nested data collections in their own `data` key, so
 * a collection arrives as `{ data: [...] }` while the generated type says
 * `T[]`. Same unwrap a deployment's steps need.
 */
const unwrap = <T>(value: unknown): T[] => {
    if (Array.isArray(value)) return value as T[]
    if (value && typeof value === 'object' && 'data' in value) {
        return ((value as { data: T[] }).data ?? []) as T[]
    }

    return []
}

const toPlan = (raw: any): MigrationPlan => ({
    ...raw,
    localResources: unwrap<string>(raw.localResources),
    transportsEjectingMedia: unwrap<MigrationTransport>(
        raw.transportsEjectingMedia
    ),
    candidates: unwrap<MigrationCandidate>(raw.candidates),
})

const toPreview = (raw: any): MigrationPreview => ({
    ...raw,
    preserved: unwrap<MigrationAddress>(raw.preserved),
    released: unwrap<MigrationAddress>(raw.released),
    allocated: unwrap<MigrationAddress>(raw.allocated),
    storages: unwrap<MigrationStorage>(raw.storages),
    networks: unwrap<any>(raw.networks).map(network => ({
        ...network,
        missingPools: unwrap<string>(network.missingPools),
    })),
    changes: raw.changes && {
        ...raw.changes,
        storages: unwrap(raw.changes.storages),
        addresses: unwrap(raw.changes.addresses),
        ports: unwrap(raw.changes.ports),
    },
})

/** Where on the node a server goes. Null leaves it to the panel, which fills in the same names. */
export interface MigrationPlacement {
    storageId: number | null
    networkId: number | null
}

const getMigrationPlan = async (uuid: string): Promise<MigrationPlan> =>
    toPlan((await apiFetch<DataResponse<any>>(planRoute(uuid))).data)

const getMigrationPreview = async (
    uuid: string,
    nodeId: number,
    transport: MigrationTransport | null,
    { storageId, networkId }: MigrationPlacement
): Promise<MigrationPreview> =>
    toPreview(
        (
            await apiFetch<DataResponse<any>>(
                previewRoute([uuid, nodeId], {
                    query: {
                        transport: transport ?? undefined,
                        storage_id: storageId ?? undefined,
                        network_interface_id: networkId ?? undefined,
                    },
                })
            )
        ).data
    )

export const migrationQueries = {
    all: () => ['admin', 'server-migration'] as const,
    plan: (uuid: string | null | undefined) =>
        queryOptions({
            queryKey: [...migrationQueries.all(), 'plan', uuid] as const,
            queryFn: () => getMigrationPlan(uuid!),
            enabled: !!uuid,
            // The verdict turns on live Proxmox state and on pool attachments
            // an operator may be editing in another tab; a cached one is a
            // dialog telling somebody something that is no longer true.
            staleTime: 0,
        }),
    preview: (
        uuid: string | null | undefined,
        nodeId: number | null,
        transport: MigrationTransport | null,
        placement: MigrationPlacement
    ) =>
        queryOptions({
            queryKey: [
                ...migrationQueries.all(),
                'preview',
                uuid,
                nodeId,
                transport,
                placement,
            ] as const,
            queryFn: () =>
                getMigrationPreview(uuid!, nodeId!, transport, placement),
            enabled: !!uuid && nodeId != null,
            staleTime: 0,
        }),
}

export const useMigrationPlan = (uuid: string | null | undefined) =>
    useQuery(migrationQueries.plan(uuid))

export const useMigrationPreview = (
    uuid: string | null | undefined,
    nodeId: number | null,
    transport: MigrationTransport | null,
    placement: MigrationPlacement
) =>
    useQuery({
        ...migrationQueries.preview(uuid, nodeId, transport, placement),
        // Another storage or network on the same node keeps the last answer up
        // while the new one is fetched, so the dialog keeps its height.
        placeholderData: (previous, query) =>
            query?.queryKey[4] === nodeId && query.queryKey[5] === transport
                ? previous
                : undefined,
    })

/** What a move does to one of several servers, or why the panel couldn't say. */
export interface MigrationCheck {
    preview?: MigrationPreview
    error?: unknown
    /** False while another storage or network is being checked. */
    isCurrent: boolean
}

/** Each asks both nodes, so a long list of them goes a few at a time. */
const CHECKS_AT_ONCE = 4

/**
 * What moving each of these servers to one node does to it. They come in one
 * after another. The last answer stays until the next one is in, so the list
 * doesn't jump when another storage is picked.
 */
export const useMigrationChecks = (
    uuids: string[],
    nodeId: number | null,
    { storageId, networkId }: MigrationPlacement
): Record<string, MigrationCheck> => {
    const asked = JSON.stringify([uuids, nodeId, storageId, networkId])
    const [answers, setAnswers] = useState<
        Record<string, MigrationCheck & { nodeId: number; asked: string }>
    >({})

    useEffect(() => {
        if (nodeId === null) return

        let isWanted = true

        void settleInTurn(
            uuids,
            async uuid => {
                if (!isWanted) return

                const answer = await getMigrationPreview(uuid, nodeId, null, {
                    storageId,
                    networkId,
                }).then(
                    preview => ({ preview }),
                    (error: unknown) => ({ error })
                )

                if (!isWanted) return

                setAnswers(known => ({
                    ...known,
                    [uuid]: { ...answer, nodeId, asked, isCurrent: true },
                }))
            },
            CHECKS_AT_ONCE
        )

        return () => {
            isWanted = false
        }
        // `asked` is all of them.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [asked])

    return Object.fromEntries(
        Object.entries(answers)
            .filter(([, answer]) => answer.nodeId === nodeId)
            .map(([uuid, answer]) => [
                uuid,
                { ...answer, isCurrent: answer.asked === asked },
            ])
    )
}

/**
 * A member of the server's cluster can be listed twice, once per transport, so
 * a row is picked by node and transport together.
 */
export const candidateKey = (candidate: MigrationCandidate): string =>
    `${candidate.nodeId}:${candidate.transport}`

export const migrateServer = async (
    uuid: string,
    candidate: MigrationCandidate,
    { storageId, networkId }: MigrationPlacement,
    acknowledgeAddressChange: boolean
): Promise<void> => {
    await apiFetch(migrateRoute(uuid), {
        body: {
            node_id: candidate.nodeId,
            transport: candidate.transport,
            storage_id: storageId,
            network_interface_id: networkId,
            acknowledge_address_change: acknowledgeAddressChange,
        },
    })
}

/** Moves servers to one node, one after another, in this order. */
export const queueMigrations = async (
    uuids: string[],
    nodeId: number,
    { storageId, networkId }: MigrationPlacement,
    acknowledgeAddressChange: boolean
): Promise<void> => {
    await apiFetch(queueRoute(), {
        body: {
            node_id: nodeId,
            servers: uuids,
            storage_id: storageId,
            network_interface_id: networkId,
            acknowledge_address_change: acknowledgeAddressChange,
        },
    })
}

/** Takes a server that waits for its turn out of the queue. */
export const useLeaveMigrationQueue = () =>
    useMutation({
        mutationFn: (uuid: string) =>
            apiFetch(leaveQueueRoute(), { body: { servers: [uuid] } }),
        onSettled: () =>
            queryClient.invalidateQueries({ queryKey: serverQueries.all() }),
    })

/** Undoes a running migration. The server's page follows its progress. */
export const useCancelMigration = () =>
    useMutation({
        mutationFn: (uuid: string) => apiFetch(cancelRoute(uuid)),
        onSettled: () =>
            queryClient.invalidateQueries({ queryKey: serverQueries.all() }),
    })

/** Takes a server out of the failed ones once an admin has seen why it didn't move. */
export const useDismissMigrationFailure = () =>
    useMutation({
        mutationFn: (uuid: string) => apiFetch(dismissFailureRoute(uuid)),
        onSuccess: () =>
            queryClient.invalidateQueries({ queryKey: serverQueries.all() }),
    })
