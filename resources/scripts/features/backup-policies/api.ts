import {
    backupModes,
    cadenceShape,
    compressionTypes,
    refineCadence,
    toCadencePayload,
} from '@/features/backup-schedules/schema.ts'
import BackupPolicyController from '@/wayfinder/actions/App/Http/Controllers/Admin/BackupPolicyController'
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
                    { params: nodeId ? { 'filter[node]': nodeId } : {} }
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
            .min(1, 'Required')
            .max(40, 'Must be at most 40 characters'),
        appliesToAllNodes: z.boolean(),
        nodeIds: z.array(z.number()),
        ...cadenceShape,
        clientsCanChange: z.boolean(),
        clientsCanDisable: z.boolean(),
        mode: z.enum(backupModes),
        compressionType: z.enum(compressionTypes),
    })
    .superRefine((value, ctx) => {
        refineCadence(value, ctx)

        if (!value.appliesToAllNodes && value.nodeIds.length === 0) {
            ctx.addIssue({
                code: 'custom',
                path: ['nodeIds'],
                message: 'Pick at least one node',
            })
        }
    })

export type PolicyForm = z.input<typeof policySchema>

const toPayload = (values: PolicyForm) => ({
    name: values.name,
    ...toCadencePayload(values),
    applies_to_all_nodes: values.appliesToAllNodes,
    ...(!values.appliesToAllNodes && { node_ids: values.nodeIds }),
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

export const refreshPolicies = () =>
    queryClient.invalidateQueries({ queryKey: policyQueries.all() })
