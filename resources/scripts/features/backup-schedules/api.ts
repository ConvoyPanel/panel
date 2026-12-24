import { serverKey } from '@/features/servers/server-key.ts'
import BackupPolicyOverrideController from '@/wayfinder/actions/App/Http/Controllers/Client/Servers/BackupPolicyOverrideController'
import BackupScheduleController from '@/wayfinder/actions/App/Http/Controllers/Client/Servers/BackupScheduleController'
import { queryOptions } from '@tanstack/react-query'
import { AxiosError } from 'axios'

import { type DataResponse, type Route, apiFetch } from '@/lib/api'
import { queryClient } from '@/lib/query-client.ts'

type RawScheduleRow = App.Data.Server.Backup.BackupScheduleData

export type ScheduleRow = Omit<RawScheduleRow, 'nextRunAt' | 'lastRunAt'> & {
    nextRunAt: Date | null
    lastRunAt: Date | null
}

export interface ServerSchedules {
    /** Policies first, then the server's own schedules. */
    rows: ScheduleRow[]
    /** The server's backup count limit; -1 is no limit. */
    limit: number
    /**
     * Slots already spoken for: what every running schedule and policy keeps,
     * plus the backups none of them will rotate.
     */
    committed: number
    /** False when backups go to a Proxmox Backup Server, which has no such option. */
    canCompress: boolean
    /** Whether this user may add, change and remove schedules. */
    canManage: boolean
}

const toRow = (raw: RawScheduleRow): ScheduleRow => ({
    ...raw,
    nextRunAt: raw.nextRunAt ? new Date(raw.nextRunAt) : null,
    lastRunAt: raw.lastRunAt ? new Date(raw.lastRunAt) : null,
})

const untilNextRun = (rows: ScheduleRow[] = []): number | false => {
    const next = rows.flatMap(row =>
        row.isEnabled && row.nextRunAt ? [row.nextRunAt.getTime()] : []
    )
    if (next.length === 0) return false

    // Schedules start within the minute. One that is late is asked about every
    // half minute, and none is waited for longer than an hour at once.
    const wait = Math.min(...next) - Date.now() + 15_000

    return Math.min(Math.max(wait, 30_000), 3_600_000)
}

export const scheduleQueries = {
    all: (serverUuid: string) =>
        ['server', serverKey(serverUuid), 'backup-schedules'] as const,

    list: (serverUuid: string) =>
        queryOptions({
            queryKey: scheduleQueries.all(serverUuid),
            queryFn: async (): Promise<ServerSchedules> => {
                const res = await apiFetch<{
                    data: RawScheduleRow[]
                    meta: Omit<ServerSchedules, 'rows'>
                }>(BackupScheduleController.index(serverUuid))

                return { rows: res.data.map(toRow), ...res.meta }
            },
            // Again once the next of them has started, which moves its next run.
            refetchInterval: query => untilNextRun(query.state.data?.rows),
        }),
}

export const isPolicy = (row: ScheduleRow) => row.kind === 'policy'

/** A policy row the client can neither change nor turn off. */
export const isLocked = (row: ScheduleRow) =>
    isPolicy(row) && !row.canChange && !row.canDisable

/**
 * Slots the rest of the server holds, with this row's own share set aside: what
 * it keeps, or, while it's off, the backups it made earlier.
 */
export const committedWithout = (
    schedules: ServerSchedules,
    row?: ScheduleRow
): number =>
    schedules.committed - (row ? (row.isEnabled ? row.keep : row.existing) : 0)

/**
 * The API's own words where it has them: a full server says how many slots
 * are left, a locked policy says it can't be changed.
 */
export const errorMessage = (e: unknown, fallback: string): string =>
    e instanceof AxiosError && e.response?.data?.message
        ? e.response.data.message
        : fallback

const row = async (
    route: Route,
    body?: Record<string, unknown>
): Promise<ScheduleRow> =>
    toRow((await apiFetch<DataResponse<RawScheduleRow>>(route, { body })).data)

export const createSchedule = (
    serverUuid: string,
    body: Record<string, unknown>
) => row(BackupScheduleController.store(serverUuid), body)

export const updateSchedule = (
    serverUuid: string,
    scheduleUuid: string,
    body: Record<string, unknown>
) =>
    row(
        BackupScheduleController.update({
            server: serverUuid,
            backupSchedule: scheduleUuid,
        }),
        body
    )

export const deleteSchedule = (serverUuid: string, scheduleUuid: string) =>
    apiFetch<void>(
        BackupScheduleController.destroy({
            server: serverUuid,
            backupSchedule: scheduleUuid,
        })
    )

export const updatePolicy = (
    serverUuid: string,
    policyUuid: string,
    body: Record<string, unknown>
) =>
    row(
        BackupPolicyOverrideController.update({
            server: serverUuid,
            backupPolicy: policyUuid,
        }),
        body
    )

export const resetPolicy = (serverUuid: string, policyUuid: string) =>
    row(
        BackupPolicyOverrideController.reset({
            server: serverUuid,
            backupPolicy: policyUuid,
        })
    )

/** Puts a changed row back in the list, then refetches the slot count. */
export const replaceRow = async (serverUuid: string, next: ScheduleRow) => {
    queryClient.setQueryData<ServerSchedules>(
        scheduleQueries.all(serverUuid),
        current =>
            current && {
                ...current,
                rows: current.rows.some(r => r.uuid === next.uuid)
                    ? current.rows.map(r => (r.uuid === next.uuid ? next : r))
                    : [...current.rows, next],
            }
    )

    await queryClient.invalidateQueries({
        queryKey: scheduleQueries.all(serverUuid),
    })
}
