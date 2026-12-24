import {
    backupModes,
    cadenceShape,
    compressionTypes,
    refineCadence,
    toCadencePayload,
} from '@/features/backup-schedules/schema.ts'
import {
    refineTarget,
    targetShape,
    toTargetPayload,
} from '@/features/policies/target.ts'
import BackupPolicyController from '@/wayfinder/actions/App/Http/Controllers/Admin/BackupPolicyController'
import { t } from '@lingui/core/macro'
import { queryOptions, useQuery } from '@tanstack/react-query'
import { z } from 'zod'

import { type DataResponse, apiFetch } from '@/lib/api'
import { queryClient } from '@/lib/query-client.ts'

// Served on the panel (`/api/admin`) and the Application API
// (`/api/application`), so Wayfinder emits URI-keyed dictionaries; the panel
// uses the admin URIs.
const indexRoute = BackupPolicyController.index['/api/admin/backup-policies']
const storeRoute = BackupPolicyController.store['/api/admin/backup-policies']
const updateRoute =
    BackupPolicyController.update['/api/admin/backup-policies/{backup_policy}']
const destroyRoute =
    BackupPolicyController.destroy['/api/admin/backup-policies/{backup_policy}']

type RawPolicy = App.Data.Server.Backup.BackupPolicyData

export type BackupPolicy = Omit<
    RawPolicy,
    'nextRunAt' | 'createdAt' | 'lastRun'
> & {
    nextRunAt: Date | null
    createdAt: Date
    lastRun:
        | (Omit<App.Data.Server.Backup.BackupPolicyRunData, 'ranAt'> & {
              ranAt: Date
          })
        | null
}

const toPolicy = (raw: RawPolicy): BackupPolicy => ({
    ...raw,
    nextRunAt: raw.nextRunAt ? new Date(raw.nextRunAt) : null,
    createdAt: new Date(raw.createdAt),
    lastRun: raw.lastRun
        ? { ...raw.lastRun, ranAt: new Date(raw.lastRun.ranAt) }
        : null,
})

export const policyQueries = {
    all: () => ['admin', 'backup-policies'] as const,

    /** Every policy, or the ones that cover a node. */
    list: (nodeId?: number) =>
        queryOptions({
            queryKey: [...policyQueries.all(), 'list', nodeId ?? null] as const,
            queryFn: async (): Promise<BackupPolicy[]> => {
                const res = await apiFetch<DataResponse<RawPolicy[]>>(
                    indexRoute(),
                    { params: nodeId ? { 'filter[node_id]': nodeId } : {} }
                )

                return res.data.map(toPolicy)
            },
        }),
}

export const useBackupPolicies = (nodeId?: number) =>
    useQuery(policyQueries.list(nodeId))

export const policySchema = z
    .object({
        name: z
            .string()
            .trim()
            .min(1, { error: () => t`Required` })
            .max(40, { error: () => t`Must be at most 40 characters` }),
        ...targetShape,
        ...cadenceShape,
        clientsCanChange: z.boolean(),
        clientsCanDisable: z.boolean(),
        mode: z.enum(backupModes),
        compressionType: z.enum(compressionTypes),
    })
    .superRefine((value, ctx) => {
        refineCadence(value, ctx)

        refineTarget(value, ctx)
    })

export type PolicyForm = z.input<typeof policySchema>

const toPayload = (values: PolicyForm) => ({
    name: values.name,
    ...toCadencePayload(values),
    ...toTargetPayload(values),
    clients_can_change: values.clientsCanChange,
    clients_can_disable: values.clientsCanDisable,
    mode: values.mode,
    compression_type: values.compressionType,
})

export const createPolicy = async (values: PolicyForm) =>
    toPolicy(
        (
            await apiFetch<DataResponse<RawPolicy>>(storeRoute(), {
                body: toPayload(values),
            })
        ).data
    )

export const updatePolicy = async (
    uuid: string,
    values: PolicyForm | { is_enabled: boolean }
) =>
    toPolicy(
        (
            await apiFetch<DataResponse<RawPolicy>>(updateRoute(uuid), {
                body: 'name' in values ? toPayload(values) : values,
            })
        ).data
    )

export const deletePolicy = (uuid: string) => apiFetch<void>(destroyRoute(uuid))

/** Pauses or resumes a policy, with its switch moving right away. */
export const togglePolicy = async (uuid: string, isEnabled: boolean) => {
    const queryKey = [...policyQueries.all(), 'list']
    await queryClient.cancelQueries({ queryKey })
    const previous = queryClient.getQueriesData<BackupPolicy[]>({ queryKey })

    queryClient.setQueriesData<BackupPolicy[]>({ queryKey }, policies =>
        policies?.map(policy =>
            policy.uuid === uuid ? { ...policy, isEnabled } : policy
        )
    )

    try {
        await updatePolicy(uuid, { is_enabled: isEnabled })
    } catch (e) {
        previous.forEach(([key, policies]) =>
            queryClient.setQueryData(key, policies)
        )
        throw e
    } finally {
        void refreshPolicies()
    }
}

export const refreshPolicies = () =>
    queryClient.invalidateQueries({ queryKey: policyQueries.all() })
