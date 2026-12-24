import { refreshPolicies } from '@/features/backup-policies/api.ts'
import {
    BYTES_PER_MB,
    overagePenaltyFields,
    overagePenaltyPayload,
    refineOveragePenalty,
} from '@/features/bandwidth/overage-penalty.ts'
import { refreshFirewallPolicies } from '@/features/firewall-policies/api.ts'
import { tagsProblem } from '@/features/policies/target.ts'
import {
    type ConsolidatorFn,
    type TimeRange,
    rawDataToDeployment,
} from '@/features/servers/detail/api.ts'
import { rawDataToServerResources } from '@/features/servers/transforms'
import type { Address } from '@/types/address.ts'
import {
    type PaginatedServers,
    type Server,
    ServerLifecycle,
    type ServerResources,
    type ServerTimepointData,
} from '@/types/server'
import { chunk, settleInTurn } from '@/utils/batches.ts'
import { type QueryBuilderParams, withQueryBuilderParams } from '@/utils/http'
import { serverPassword } from '@/utils/validation.ts'
import ServerController from '@/wayfinder/actions/App/Http/Controllers/Admin/ServerController'
import ServerTagController from '@/wayfinder/actions/App/Http/Controllers/Admin/ServerTagController'
import BackupController from '@/wayfinder/actions/App/Http/Controllers/Admin/Servers/BackupController'
import DeploymentController from '@/wayfinder/actions/App/Http/Controllers/Admin/Servers/DeploymentController'
import ResourceController from '@/wayfinder/actions/App/Http/Controllers/Admin/Servers/ResourceController'
import StatisticController from '@/wayfinder/actions/App/Http/Controllers/Admin/Servers/StatisticController'
import { t } from '@lingui/core/macro'
import {
    type UseQueryOptions,
    keepPreviousData,
    queryOptions,
    useMutation,
    useQuery,
} from '@tanstack/react-query'
import { z } from 'zod'

import { type DataResponse, type PaginatedResponse, apiFetch } from '@/lib/api'
import { queryClient } from '@/lib/query-client.ts'
import {
    rawDataToServer,
    rawDataToServerTimepointData,
} from '@/lib/transformers/server.ts'

export type ServerQueryParams = QueryBuilderParams<
    '*' | 'name' | 'hostname' | 'node_id' | 'user_id' | 'tags'
>

const vlanTagSchema = z.preprocess(
    value => (value === '' || value == null ? null : value),
    z.coerce.number().int().min(1).max(4094).nullable()
)

// Entered in decimal MB/s and converted to bytes/s at submit, with -1 for
// uncapped (the field's switch is off). The column still stores null for that,
// but the form itself never holds a blank: an emptied field used to coerce to 0
// and cap every NIC at zero, so the sentinel is kept the way the backup limits
// keep theirs.
const speedLimitSchema = z.coerce
    .number()
    .refine(value => value === -1 || value >= 1, {
        error: () => t`Must be at least 1 MB/s`,
    })

const optionalAccountPasswordSchema = z.preprocess(
    value => (value === '' || value == null ? undefined : value),
    serverPassword().optional()
)

const required = () => t`Required`

/**
 * A number field where 0 is a real answer (no backups, a quota of nothing):
 * left empty it is "Required", not the 0 that `Number('')` would quietly make.
 * A limit's switch empties its field when turned on, so this is reachable
 * without typing anything.
 */
const filledNumber = (schema: z.ZodNumber) =>
    z.preprocess(
        value => (value === '' || value == null ? Number.NaN : Number(value)),
        schema
    )

const unlimitedOrNonNegative = filledNumber(
    z
        .number({ error: required })
        .int()
        .min(-1, { error: () => t`Must be 0 or more` })
)

/**
 * Gibibytes in the forms, converted to bytes at submit; -1 is "no
 * limit" (the limit's switch is off). Not an integer: half a GiB is a size.
 */
const gibOrUnlimited = filledNumber(z.number({ error: required })).refine(
    value => value === -1 || value >= 0,
    { error: () => t`Must be 0 or more` }
)

export const serverBuildSchema = refineOveragePenalty(
    z.object({
        cpu: z.coerce
            .number()
            .int()
            .min(1, { error: () => t`A server needs at least 1 vCPU.` }),
        // GiB, as in the create form. The API wants 128 MiB when the memory
        // changes, and leaves an older server with less alone.
        memory: z.coerce.number().min(16 / 1024, {
            error: () => t`A server needs at least 128 MiB of memory.`,
        }),
        disk: z.coerce.number().positive({
            error: () => t`A server needs at least 1 GiB of disk.`,
        }),
        backupCountLimit: unlimitedOrNonNegative,
        backupSizeLimit: gibOrUnlimited,
        bandwidthLimit: gibOrUnlimited,
        bandwidthUsage: z.coerce.number().min(0),
        bandwidthResetDay: z.coerce
            .number()
            .int()
            .min(1, { error: () => t`Pick a day from 1 to 31.` })
            .max(31, { error: () => t`Pick a day from 1 to 31.` }),
        // Blank when the server has no bridge on record, as after its bridge
        // was removed from the node. It's only sent when changed, so the rest
        // of the form still saves.
        networkInterfaceId: z.string(),
        // Blank is the bridge's own tag.
        vlanTag: z.string(),
        speedLimit: speedLimitSchema,
        ...overagePenaltyFields,
    })
)

export const tagsSchema = z.array(z.string()).superRefine((tags, ctx) => {
    const message = tagsProblem(tags)

    if (message) ctx.addIssue({ code: 'custom', message })
})

export const serverGeneralSchema = z.object({
    name: z
        .string()
        .trim()
        .min(1, { error: () => t`Required` })
        .max(40, { error: () => t`Must be at most 40 characters` }),
    hostname: z
        .string()
        .trim()
        .min(1, { error: () => t`Required` })
        .max(191, { error: () => t`Must be at most 191 characters` }),
    userId: z.string().min(1, { error: () => t`Required` }),
    /** Blank clears it. */
    externalId: z
        .string()
        .trim()
        .max(191, { error: () => t`Must be at most 191 characters` }),
    tags: tagsSchema,
})

/** Owner and names, shared by the create form and the import wizard. */
export const serverIdentityFields = {
    name: z
        .string()
        .trim()
        .min(1, { error: required })
        .max(40, { error: () => t`Must be at most 40 characters` }),
    hostname: z
        .string()
        .trim()
        .min(1, { error: required })
        .max(191, { error: () => t`Must be at most 191 characters` }),
    userId: z.string({ error: required }).min(1, { error: required }),
    tags: tagsSchema,
}

/**
 * Bandwidth, speed and backup limits, shared by the create form and the
 * import wizard. Bandwidth and backup storage are in GiB; -1 is off.
 */
export const serverLimitFields = {
    bandwidth: gibOrUnlimited,
    speedLimit: speedLimitSchema,
    backupCount: filledNumber(
        z
            .number({ error: required })
            .int({ error: () => t`Must be a whole number` })
            .min(-1, { error: () => t`Must be 0 or more` })
    ),
    backupSize: gibOrUnlimited,
}

/**
 * The admin create form: the quick dialog and the stepped page share it.
 *
 * Memory, disks, bandwidth and backup storage are held in GiB, the unit the
 * fields show, and converted to bytes at submit (see `toCreateValues` in
 * `components/admin/Create/form.ts`).
 */
export const serverSchema = z
    .object({
        ...serverIdentityFields,
        nodeId: z.string({ error: required }).min(1, { error: required }),
        // Left out, the panel picks the node's KVM storage with the most room
        // (ServerPlacementResolver). The stepped page asks for it.
        storageId: z.string().optional(),
        vmid: z
            .string()
            .optional()
            .refine(value => !value || Number(value) >= 100, {
                error: () => t`Must be 100 or more`,
            }),

        // limits
        cpu: z.coerce
            .number()
            .int({ error: () => t`Must be a whole number` })
            .min(1, { error: () => t`Must be at least 1` })
            .max(100000),
        memory: z.coerce
            .number()
            .min(0.125, { error: () => t`Must be at least 128 MiB` })
            .max(1024, { error: () => t`Must be at most 1024 GiB` }),
        disk: z.coerce
            .number()
            .int({ error: () => t`Must be a whole number` })
            .min(1, { error: () => t`Must be at least 1 GiB` })
            .max(10240, { error: () => t`Must be at most 10240 GiB` }),
        bandwidth: serverLimitFields.bandwidth,
        speedLimit: serverLimitFields.speedLimit,

        // Optional secondary/data disks, each on its own storage. The primary
        // OS disk is `storageId` + `disk` above; these become `limits.disks[]`.
        disks: z
            .array(
                z.object({
                    storageId: z
                        .string({ error: required })
                        .min(1, { error: required }),
                    size: z.coerce
                        .number()
                        .int({ error: () => t`Must be a whole number` })
                        .min(1, { error: () => t`Must be at least 1 GiB` }),
                })
            )
            .optional(),

        // backup limits
        backupCount: serverLimitFields.backupCount,
        backupSize: serverLimitFields.backupSize,

        // IP addresses. Left out, the bridge is picked with the storage.
        networkInterfaceId: z.string().optional(),
        vlanTag: vlanTagSchema,
        addressesIpv4Count: filledNumber(
            z
                .number({ error: required })
                .int({ error: () => t`Must be a whole number` })
                .min(0, { error: () => t`Must be 0 or more` })
                .max(100, { error: () => t`Must be at most 100` })
        ),
        addressesIpv6Count: filledNumber(
            z
                .number({ error: required })
                .int({ error: () => t`Must be a whole number` })
                .min(0, { error: () => t`Must be 0 or more` })
                .max(100, { error: () => t`Must be at most 100` })
        ),
        // Automatic takes the counts above from the bridge's pools; by hand,
        // these addresses and no others.
        addressMode: z.enum(['auto', 'manual']),
        addresses: z.array(z.custom<Address>()),

        // Server creation options
        deferredOsSelection: z.boolean(),
        accountPassword: optionalAccountPasswordSchema,
        sshKey: z.string().trim().optional(),
        imageUuid: z.string().optional(),
        /** By field key, for the image's provisioners. */
        provisionerFields: z
            .record(z.string(), z.string().optional())
            .optional(),
        shouldStartOnCompletion: z.boolean(),

        // Form state only, never sent: the image picker's group, the preset
        // the sizes came from, and whether the node is the panel's own pick.
        imageGroupId: z.string().optional(),
        presetUuid: z.string().optional(),
        nodeAuto: z.boolean().optional(),
        // The tags a preset asked for, which the panel's own pick keeps to.
        nodeTags: z.array(z.string()).optional(),
    })
    .superRefine((data, ctx) => {
        if (data.addressMode === 'manual' && data.addresses.length === 0) {
            ctx.addIssue({
                code: 'custom',
                path: ['addresses'],
                message: t`Choose at least one address`,
            })
        }
        if (!data.deferredOsSelection) {
            // Either gets the owner in.
            if (!data.accountPassword && !data.sshKey) {
                ctx.addIssue({
                    code: 'custom',
                    path: ['accountPassword'],
                    message: required(),
                })
            }
            if (!data.imageUuid) {
                ctx.addIssue({
                    code: 'custom',
                    path: ['imageUuid'],
                    message: required(),
                })
            }
        }
    })

// The admin ServerController is served under both the panel (`/api/admin`) and
// Application (`/api/application`) prefixes, so Wayfinder emits URI-keyed
// dictionaries — reference the admin route explicitly.
const indexRoute = ServerController.index['/api/admin/servers']
const showRoute = ServerController.show['/api/admin/servers/{server}']
const storeRoute = ServerController.store['/api/admin/servers']
const updateRoute = ServerController.update['/api/admin/servers/{server}']
const updateBuildRoute =
    ServerController.updateBuild['/api/admin/servers/{server}/settings/build']
const destroyRoute = ServerController.destroy['/api/admin/servers/{server}']

export const getServers = async (
    params: ServerQueryParams
): Promise<PaginatedServers> => {
    const res = await apiFetch<PaginatedResponse<Server>>(indexRoute(), {
        params: withQueryBuilderParams(params),
    })

    return {
        items: res.data.map(rawDataToServer),
        pagination: res.pagination,
    }
}

/** Every server the list matches, whatever page it's on. */
export const getAllServers = async (
    params: ServerQueryParams
): Promise<Server[]> => {
    const read = (page: number) => getServers({ ...params, page, perPage: 100 })
    const first = await read(1)
    const rest = await settleInTurn(
        Array.from(
            { length: first.pagination.totalPages - 1 },
            (_, i) => i + 2
        ),
        read,
        4
    )

    return [
        ...first.items,
        ...rest.flatMap(result => {
            if (result.status === 'rejected') throw result.reason
            return result.value.items
        }),
    ]
}

export const getServer = async (id: number) =>
    rawDataToServer(
        (await apiFetch<DataResponse<unknown>>(showRoute(String(id)))).data
    )

/** The stages a server leaves by itself, usually within minutes. */
const passing: ServerLifecycle[] = [
    ServerLifecycle.Installing,
    ServerLifecycle.RestoringBackup,
    ServerLifecycle.Migrating,
    ServerLifecycle.Deleting,
]

/** How often a list of servers is read again: closely while one is changing. */
export const listRefetchInterval = (
    servers: Pick<PaginatedServers, 'items'> | undefined
) =>
    servers?.items.some(
        ({ lifecycle, waitsToMoveTo }) =>
            waitsToMoveTo !== null || passing.includes(lifecycle)
    )
        ? 5_000
        : 30_000

export const serverQueries = {
    all: () => ['admin', 'servers'] as const,
    lists: () => [...serverQueries.all(), 'list'] as const,
    list: (params: ServerQueryParams) =>
        queryOptions({
            queryKey: [...serverQueries.lists(), params] as const,
            queryFn: () => getServers(params),
            placeholderData: keepPreviousData,
            refetchInterval: ({ state }) => listRefetchInterval(state.data),
        }),
    onNode: (nodeId: number | undefined) =>
        queryOptions({
            queryKey: [...serverQueries.all(), 'on-node', nodeId] as const,
            queryFn: () => getAllServers({ filters: { node_id: nodeId } }),
            enabled: nodeId !== undefined,
            staleTime: 0,
        }),
    details: () => [...serverQueries.all(), 'detail'] as const,
    detail: (id: number | null | undefined) =>
        queryOptions({
            queryKey: [...serverQueries.details(), id] as const,
            queryFn: () => getServer(id!),
            enabled: id != null,
        }),
}

const deploymentRoute =
    DeploymentController.getDeployment['/api/admin/servers/{server}/deployment']

/**
 * The server's latest deployment: the failed one while the server is Install
 * failed. Keyed on the lifecycle too, so it is read again when that moves.
 */
export const serverDeploymentQuery = (uuid: string, lifecycle: string) =>
    queryOptions({
        queryKey: [...serverQueries.all(), uuid, 'deployment', lifecycle],
        queryFn: async () =>
            rawDataToDeployment(
                await apiFetch<DataResponse<any> | ''>(deploymentRoute(uuid))
            ),
    })

const statisticsRoute =
    StatisticController['/api/admin/servers/{server}/statistics']
const resourcesRoute =
    ResourceController['/api/admin/servers/{server}/resources']

/**
 * A server's usage history and disk use through the admin API, for the admin
 * overview's Usage tray. The client endpoints serve the same data but refuse
 * an administrator who may only read servers. Same signatures as the client
 * `serverQueries.statistics` and `.resources`, so the tray takes either.
 */
export const serverUsageQueries = {
    statistics: (
        uuid: string,
        from: TimeRange,
        consolidator: ConsolidatorFn = 'AVERAGE'
    ) =>
        queryOptions({
            queryKey: [
                ...serverQueries.all(),
                uuid,
                'statistics',
                from,
                consolidator,
            ] as const,
            queryFn: async (): Promise<ServerTimepointData[]> => {
                const { data } = await apiFetch<DataResponse<unknown[]>>(
                    statisticsRoute(uuid),
                    { params: { from, consolidator } }
                )

                return data.map(rawDataToServerTimepointData)
            },
        }),
    resources: (uuid: string) =>
        queryOptions({
            queryKey: [...serverQueries.all(), uuid, 'resources'] as const,
            queryFn: async (): Promise<ServerResources> =>
                rawDataToServerResources(
                    (
                        await apiFetch<DataResponse<unknown>>(
                            resourcesRoute(uuid)
                        )
                    ).data
                ),
            refetchInterval: 60000,
        }),
}

const tagsRoute = ServerTagController.index['/api/admin/servers/tags']
const updateTagsRoute = ServerTagController.update['/api/admin/servers/tags']

export interface ServerTag {
    tag: string
    serverCount: number
}

/** Every tag in use across servers, for suggesting and filtering by one. */
export const serverTagsQuery = queryOptions({
    queryKey: [...serverQueries.all(), 'tags'] as const,
    queryFn: async () =>
        (await apiFetch<DataResponse<ServerTag[]>>(tagsRoute())).data,
})

export const useServerTags = () => useQuery(serverTagsQuery)

/**
 * After a server's tags change: the tags in use, and the policies, which
 * count the servers they cover.
 */
export const refreshServerTags = () =>
    Promise.all([
        queryClient.invalidateQueries({ queryKey: serverTagsQuery.queryKey }),
        refreshFirewallPolicies(),
        refreshPolicies(),
    ])

interface TagChange {
    servers: string[]
    add: string[]
    remove: string[]
}

/** The most servers the endpoint takes at once. */
const MAX_TAGGED = 500

/** Adds tags to servers and takes others off, leaving the rest of their tags. */
export const updateServerTags = async ({ servers, add, remove }: TagChange) => {
    for (const some of chunk(servers, MAX_TAGGED)) {
        await apiFetch<void>(updateTagsRoute(), {
            body: { servers: some, add, remove },
        })
    }
}

export const useUpdateServerTags = () =>
    useMutation({
        mutationFn: updateServerTags,
        onSuccess: () =>
            Promise.all([
                queryClient.invalidateQueries({
                    queryKey: serverQueries.all(),
                }),
                refreshServerTags(),
            ]),
    })

export const useServers = (params: ServerQueryParams) =>
    useQuery(serverQueries.list(params))

export const useServer = (
    id: number | null,
    options?: Pick<
        UseQueryOptions<Server>,
        'refetchInterval' | 'refetchOnWindowFocus'
    >
) =>
    useQuery({
        ...serverQueries.detail(id),
        ...options,
    } as UseQueryOptions<Server>)

/**
 * Starts deleting a server. The VM is destroyed in the background, and the
 * server stays listed as Deleting until it's gone. `noPurge` removes it from
 * Convoy at once and leaves the VM on Proxmox.
 */
export const deleteServer = async (
    uuid: string,
    { noPurge = false }: { noPurge?: boolean } = {}
): Promise<void> => {
    await apiFetch(destroyRoute(uuid), {
        body: noPurge ? { no_purge: true } : undefined,
    })
}

/** Callers refresh `serverQueries.all()`, once they've left the server's page. */
export const useDeleteServer = () =>
    useMutation({
        mutationFn: ({ uuid, noPurge }: { uuid: string; noPurge: boolean }) =>
            deleteServer(uuid, { noPurge }),
    })

const suspendRoute =
    ServerController.suspend['/api/admin/servers/{server}/settings/suspend']
const unsuspendRoute =
    ServerController.unsuspend['/api/admin/servers/{server}/settings/unsuspend']

let listRefreshes: ReturnType<typeof setTimeout>[] = []

/**
 * Reads the lists again once a server that was just told to start or stop has
 * had the time to: the panel looks three seconds after it asked, and again
 * while the guest is still on its way.
 */
export const refreshListsOncePowered = () => {
    // Several servers in a row need it once, after the last.
    listRefreshes.forEach(clearTimeout)
    listRefreshes = [6_000, 15_000].map(delay =>
        setTimeout(
            () =>
                void queryClient.invalidateQueries({
                    queryKey: serverQueries.lists(),
                }),
            delay
        )
    )
}

/**
 * Force-stops the guest and shuts the owner out. The live power state's key
 * sits under `serverQueries.all()`, so it is refetched too.
 */
export const useSuspendServer = () =>
    useMutation({
        mutationFn: ({
            uuid,
            reason,
            sendEmail,
        }: {
            uuid: string
            reason: string
            sendEmail: boolean
        }) =>
            apiFetch(suspendRoute(uuid), {
                body: { reason: reason || null, send_email: sendEmail },
            }),
        // Not awaited: the live state of a server on a node that doesn't answer
        // takes as long as its timeout.
        onSuccess: () => {
            void queryClient.invalidateQueries({
                queryKey: serverQueries.all(),
            })
            refreshListsOncePowered()
        },
    })

/** Gives a suspended server back to its owner, and starts it if it was running. */
export const useUnsuspendServer = () =>
    useMutation({
        mutationFn: (uuid: string) => apiFetch(unsuspendRoute(uuid)),
        onSuccess: () => {
            void queryClient.invalidateQueries({
                queryKey: serverQueries.all(),
            })
            refreshListsOncePowered()
        },
    })

const applySettingsRoute =
    BackupController.applySettings[
        '/api/admin/servers/{server}/backups/apply-settings'
    ]

/** Retries the settings that couldn't be applied after a restore. */
export const useApplyRestoredSettings = () =>
    useMutation({
        mutationFn: (uuid: string) => apiFetch(applySettingsRoute(uuid)),
        onSuccess: () =>
            queryClient.invalidateQueries({ queryKey: serverQueries.all() }),
    })

const confirmGuestRoute =
    ServerController.confirmGuest['/api/admin/servers/{server}/confirm-guest']

/** Tells Convoy that the VM it didn't recognize is the server's. */
export const useConfirmGuest = () =>
    useMutation({
        mutationFn: (uuid: string) => apiFetch(confirmGuestRoute(uuid)),
        onSuccess: () =>
            queryClient.invalidateQueries({ queryKey: serverQueries.all() }),
    })

/** Loads the server before its page renders, so a 404 can become the not-found page. */
export const preloadServer = (id: number) =>
    queryClient.ensureQueryData(serverQueries.detail(id))

export const createServer = async ({
    name,
    hostname,
    nodeId,
    storageId,
    userId,
    vmid,
    tags,
    cpu,
    memory,
    disk,
    bandwidth,
    speedLimit,
    disks,
    backupCount,
    backupSize,
    networkInterfaceId,
    vlanTag,
    addressesIpv4Count,
    addressesIpv6Count,
    addressMode,
    addresses,
    deferredOsSelection,
    accountPassword,
    sshKey,
    imageUuid,
    provisionerFields,
    shouldStartOnCompletion,
}: z.infer<typeof serverSchema>) =>
    rawDataToServer(
        (
            await apiFetch<DataResponse<unknown>>(storeRoute(), {
                body: {
                    name,
                    hostname,
                    node_id: Number(nodeId),
                    // Left out (not 0) so the panel picks the node's storage
                    // and bridge itself; see ServerPlacementResolver.
                    storage_id: storageId ? Number(storageId) : undefined,
                    user_id: Number(userId),
                    vmid: vmid ? Number(vmid) : undefined,
                    tags,
                    limits: {
                        cpu,
                        memory,
                        disk,
                        bandwidth,
                        // -1 (uncapped) is stored as a null column.
                        speed_limit:
                            speedLimit === -1
                                ? null
                                : Math.round(speedLimit * BYTES_PER_MB),
                        disks: disks?.map(d => ({
                            storage_id: Number(d.storageId),
                            size: d.size,
                        })),
                        backups: {
                            count: backupCount,
                            size: backupSize,
                        },
                        network_interface_id: networkInterfaceId
                            ? Number(networkInterfaceId)
                            : undefined,
                        vlan_tag: vlanTag,
                        // Counts above zero make the panel allocate and
                        // ignore the list, so a hand-picked list sends none.
                        ...(addressMode === 'manual'
                            ? {
                                  addresses_ipv4_count: 0,
                                  addresses_ipv6_count: 0,
                                  addresses: addresses.map(
                                      address => address.id
                                  ),
                              }
                            : {
                                  addresses_ipv4_count: addressesIpv4Count,
                                  addresses_ipv6_count: addressesIpv6Count,
                              }),
                    },
                    deferred_os_selection: deferredOsSelection,
                    account_password: accountPassword,
                    ssh_keys: sshKey ? [sshKey] : undefined,
                    image_uuid: imageUuid,
                    // Only a build from an image runs provisioners; anything
                    // else would send fields the panel has nothing to match.
                    provisioner_fields: deferredOsSelection
                        ? undefined
                        : provisionerFields,
                    should_start_on_completion: shouldStartOnCompletion,
                },
            })
        ).data
    )

/**
 * The general-info PATCH: name, hostname, owner, external ID and tags. A new
 * hostname is written to the VM on Proxmox too.
 *
 * Changing `userId` hands the server to that account, which drops everyone it
 * was shared with. Leave it out to keep the owner.
 */
export const updateServerGeneral = async (
    serverId: number,
    {
        name,
        hostname,
        userId,
        externalId,
        tags,
    }: Partial<z.infer<typeof serverGeneralSchema>>
): Promise<Server> =>
    rawDataToServer(
        (
            await apiFetch<DataResponse<unknown>>(
                updateRoute(String(serverId)),
                {
                    body: {
                        name,
                        hostname,
                        user_id: userId ? Number(userId) : undefined,
                        external_id: externalId === '' ? null : externalId,
                        tags,
                    },
                }
            )
        ).data
    )

const MEBIBYTE = 1024 * 1024

/** Only what was edited. Anything left out keeps the value the server has. */
export type ServerBuildUpdate = Partial<
    Pick<
        z.infer<typeof serverBuildSchema>,
        | 'cpu'
        | 'memory'
        | 'disk'
        | 'backupCountLimit'
        | 'backupSizeLimit'
        | 'bandwidthLimit'
        | 'bandwidthUsage'
        | 'bandwidthResetDay'
        | 'speedLimit'
    >
> & {
    /** Sent only to move the server: the request checks its addresses fit. */
    network?: { networkInterfaceId: number; vlanTag: number | null }
    /** Null clears the server's own penalty, back to the node's or global one. */
    overagePenalty?: ReturnType<typeof overagePenaltyPayload>
}

/**
 * GiB as bytes, through whole MiB like the create form, passing through "not
 * sent" and -1, "no limit".
 */
const gibToBytes = (gib: number | undefined) =>
    gib === undefined || gib === -1 ? gib : Math.round(gib * 1024) * MEBIBYTE

export const updateServerBuild = async (
    serverId: number,
    payload: ServerBuildUpdate
): Promise<Server> => {
    const res = await apiFetch<DataResponse<unknown>>(
        updateBuildRoute(String(serverId)),
        {
            body: {
                // JSON drops what is undefined, so only edits are sent.
                limits: {
                    cpu: payload.cpu,
                    memory: gibToBytes(payload.memory),
                    disk: gibToBytes(payload.disk),
                    bandwidth: gibToBytes(payload.bandwidthLimit),
                    speed_limit:
                        payload.speedLimit === undefined
                            ? undefined
                            : payload.speedLimit === -1
                              ? null
                              : Math.round(payload.speedLimit * BYTES_PER_MB),
                    backups:
                        payload.backupCountLimit === undefined &&
                        payload.backupSizeLimit === undefined
                            ? undefined
                            : {
                                  count: payload.backupCountLimit,
                                  size: gibToBytes(payload.backupSizeLimit),
                              },
                    network_interface_id: payload.network?.networkInterfaceId,
                    vlan_tag: payload.network?.vlanTag,
                },
                bandwidth_usage: gibToBytes(payload.bandwidthUsage),
                bandwidth_reset_day: payload.bandwidthResetDay,
                overage_penalty: payload.overagePenalty,
            },
        }
    )

    return rawDataToServer(res.data)
}
