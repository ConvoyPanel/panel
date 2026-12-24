import { useServer } from '@/features/servers/detail/api.ts'
import { serverKey } from '@/features/servers/server-key.ts'
import { rawDataToBackup } from '@/features/servers/transforms.ts'
import type { Backup, PaginatedBackups } from '@/features/servers/types.ts'
import usePagination from '@/hooks/use-pagination.ts'
import useUrlSort from '@/hooks/use-url-sort.ts'
import {
    type QueryBuilderParams,
    withQueryBuilderParams,
} from '@/utils/http.ts'
import BackupController from '@/wayfinder/actions/App/Http/Controllers/Client/Servers/BackupController'
import { plural, t } from '@lingui/core/macro'
import { keepPreviousData, queryOptions, useQuery } from '@tanstack/react-query'
import { useParams } from '@tanstack/react-router'
import { z } from 'zod'

import { type DataResponse, type PaginatedResponse, apiFetch } from '@/lib/api'

export type BackupListParams = QueryBuilderParams<
    string,
    'name' | 'size' | 'createdAt'
>

// The index endpoint augments the standard paginated envelope with server-wide
// backup count and size totals (used for the quota display), and every backup
// row needs date/enum normalization via rawDataToBackup.
type RawBackupsResponse = PaginatedResponse<unknown> & {
    meta: {
        backupCount: number
        backupSize: number
        canCompress: boolean
    }
}

export const backupQueries = {
    all: (serverUuid: string) =>
        ['server', serverKey(serverUuid), 'backups'] as const,

    list: (serverUuid: string, params: BackupListParams = {}) =>
        queryOptions({
            queryKey: [
                ...backupQueries.all(serverUuid),
                'list',
                params,
            ] as const,
            queryFn: async (): Promise<PaginatedBackups> => {
                const res = await apiFetch<RawBackupsResponse>(
                    BackupController.index(serverUuid),
                    {
                        params: withQueryBuilderParams({
                            perPage: 20,
                            ...params,
                        }),
                    }
                )

                return {
                    items: res.data.map(rawDataToBackup),
                    pagination: res.pagination,
                    backupCount: res.meta.backupCount,
                    backupSize: res.meta.backupSize,
                    canCompress: res.meta.canCompress,
                }
            },
            placeholderData: keepPreviousData,
            // While a backup is being written, check back for its progress
            // and for it finishing. Otherwise for one a schedule started.
            refetchInterval: query =>
                query.state.data?.items.some(
                    backup => backup.completedAt === null
                )
                    ? 3000
                    : 30_000,
        }),
}

// backup_count_limit / backup_size_limit both store -1 for unlimited, against
// which a percentage — and a progress bar — is meaningless.
export const UNLIMITED = -1

export interface BackupQuota {
    /** Non-failed backups server-wide, NOT the length of the current page. */
    count: number
    size: number
    countLimit: number
    sizeLimit: number
    /**
     * A finite allowance a bar can be drawn against. Zero is deliberately NOT
     * one: `0 of 0` and an empty bar read as data when they mean "you were
     * never given any", so a limit of zero gets said in words instead.
     */
    hasCountLimit: boolean
    hasSizeLimit: boolean
    isCountUnlimited: boolean
    isSizeUnlimited: boolean
    /**
     * Every slot is in use, or the storage allowance is, so
     * BackupCreationService will refuse the next backup.
     */
    isAtCountLimit: boolean
    isAtSizeLimit: boolean
    /**
     * The node has no backup-capable storage, so BackupCreationService throws a
     * 409 regardless of the quota. Not the user's doing and not something they
     * can fix, so the action stays visible and explains itself.
     */
    hasNoStorage: boolean
    /** No slots were ever allocated — there is no action to offer at all. */
    isUnavailable: boolean
}

/** The page and sort the Backups tab has in the URL. */
export const useBackupListParams = (): BackupListParams => {
    const { page } = usePagination()
    const {
        sorting: [first],
    } = useUrlSort()

    return {
        page,
        sorts: first ? { [first.id]: first.desc ? 'desc' : 'asc' } : {},
    }
}

/**
 * Joins the server's limits to the totals the index endpoint aggregates. Reads
 * the same query key as the list, so it is a cache read rather than a second
 * request.
 */
export const useBackupQuota = (): BackupQuota | undefined =>
    useBackupQuotaQuery().quota

/** The same, for a place that holds room for it until it is known not to come. */
export const useBackupQuotaQuery = (): {
    quota: BackupQuota | undefined
    isError: boolean
} => {
    const { serverUuid } = useParams({ strict: false }) as {
        serverUuid: string
    }
    const params = useBackupListParams()
    const { data: server } = useServer()
    const { data, isError } = useQuery(backupQueries.list(serverUuid, params))

    if (!server || !data) return { quota: undefined, isError }

    const { countLimit, sizeLimit } = server.backup

    const quota = {
        count: data.backupCount,
        size: data.backupSize,
        countLimit,
        sizeLimit,
        hasCountLimit: countLimit > 0,
        hasSizeLimit: sizeLimit > 0,
        isCountUnlimited: countLimit === UNLIMITED,
        isSizeUnlimited: sizeLimit === UNLIMITED,
        isAtCountLimit:
            countLimit !== UNLIMITED && data.backupCount >= countLimit,
        isAtSizeLimit: sizeLimit !== UNLIMITED && data.backupSize >= sizeLimit,
        hasNoStorage: !server.backup.hasStorage,
        isUnavailable: countLimit === 0,
    }

    return { quota, isError }
}

/**
 * Copy for an inert Create button, or undefined when a backup may be created.
 * A server with no slots allocated renders no button at all, so it never needs
 * a reason. Storage comes first: a node with nowhere to write cannot run a
 * backup however many slots are free.
 */
export const quotaBlockedReason = (quota?: BackupQuota): string | undefined => {
    if (!quota || quota.isUnavailable) return undefined

    if (quota.hasNoStorage) {
        return t`This server’s node has no backup storage. Your administrator can add one.`
    }

    if (quota.isAtCountLimit) {
        const { countLimit } = quota

        return plural(countLimit, {
            one: 'The only backup slot is in use.',
            other: 'All # backup slots are in use.',
        })
    }

    if (quota.isAtSizeLimit) {
        return quota.hasSizeLimit
            ? t`This server’s backup storage is full. Delete a backup to make room.`
            : t`This server has no backup storage allowance.`
    }

    return undefined
}

// Mirrors StoreBackupRequest. `mode` and `compression_type` are BOTH required by
// the backend and have no config-level default, so the form always sends them —
// the Advanced disclosure just decides whether the user gets to see them.
export const backupModes = ['snapshot', 'suspend', 'kill'] as const
export const compressionTypes = ['none', 'lzo', 'gzip', 'zstd'] as const

export const createBackupSchema = z.object({
    name: z
        .string()
        .min(1, { error: () => t`Required` })
        .max(40, { error: () => t`Must be at most 40 characters` }),
    mode: z.enum(backupModes),
    compressionType: z.enum(compressionTypes),
    isLocked: z.boolean(),
})

export type CreateBackupPayload = z.infer<typeof createBackupSchema>

// Snapshot keeps the guest running; zstd is Proxmox's modern default (fast, good
// ratio). These are what a user who never opens Advanced gets.
export const createBackupDefaults: CreateBackupPayload = {
    name: '',
    mode: 'snapshot',
    compressionType: 'zstd',
    isLocked: false,
}

export const createBackup = async (
    serverUuid: string,
    payload: CreateBackupPayload
): Promise<Backup> =>
    rawDataToBackup(
        (
            await apiFetch<DataResponse<unknown>>(
                BackupController.store(serverUuid),
                {
                    body: {
                        name: payload.name,
                        mode: payload.mode,
                        compression_type: payload.compressionType,
                        is_locked: payload.isLocked,
                    },
                }
            )
        ).data
    )

/** Overwrites the server's disks with the backup. The server must be stopped. */
export const restoreBackup = async (
    serverUuid: string,
    backupUuid: string,
    {
        confirmGuest = false,
        shutDown = false,
    }: {
        confirmGuest?: boolean
        /** Shut a running server down first, and start it again afterwards. */
        shutDown?: boolean
    } = {}
): Promise<void> => {
    await apiFetch(
        BackupController.restore({ server: serverUuid, backup: backupUuid }),
        { body: { confirm_guest: confirmGuest, shut_down: shutDown } }
    )
}

/** A locked backup can't be deleted, by a person or by its schedule. */
export const setBackupLock = async (
    serverUuid: string,
    backupUuid: string,
    isLocked: boolean
): Promise<void> => {
    await apiFetch(
        BackupController.update({ server: serverUuid, backup: backupUuid }),
        { body: { is_locked: isLocked } }
    )
}

export const deleteBackup = async (
    serverUuid: string,
    backupUuid: string
): Promise<void> => {
    await apiFetch(
        BackupController.destroy({ server: serverUuid, backup: backupUuid })
    )
}
