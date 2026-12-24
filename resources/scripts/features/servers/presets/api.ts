import type { ServerPreset, ServerPresetSettings } from '@/types/server-preset'
import ServerPresetController from '@/wayfinder/actions/App/Http/Controllers/Admin/ServerPresetController'
import { t } from '@lingui/core/macro'
import { queryOptions, useQuery } from '@tanstack/react-query'
import { z } from 'zod'

import { type DataResponse, apiFetch } from '@/lib/api'
import { rawDataToServerPreset } from '@/lib/transformers/server-preset.ts'

/** A preset's own details, as the Save as preset dialog asks for them. */
export const serverPresetSchema = z.object({
    name: z
        .string()
        .min(1, { error: () => t`Name is required.` })
        .max(191),
    description: z.preprocess(
        value => (value === '' ? null : value),
        z.string().max(191).nullable()
    ),
})

/** Blank, or a number `check` accepts. The editor's fields are all text. */
const blankOr = (check: (value: number) => boolean, message: () => string) =>
    z
        .union([z.string(), z.number()])
        .transform(value => String(value).trim())
        .refine(
            value =>
                value === '' ||
                (Number.isFinite(Number(value)) && check(Number(value))),
            { error: message }
        )

const wholeFrom = (min: number, max = Number.MAX_SAFE_INTEGER) =>
    blankOr(
        value => Number.isInteger(value) && value >= min && value <= max,
        () =>
            max === Number.MAX_SAFE_INTEGER
                ? t`Must be a whole number, ${min} or more`
                : t`Must be a whole number from ${min} to ${max}`
    )

/** A limit: -1 is off (LimitField). One that is on needs its number. */
const limitWhere = (check: (value: number) => boolean, message: () => string) =>
    blankOr(value => value === -1 || check(value), message).refine(
        value => value !== '',
        { error: () => t`Enter a number, or turn this limit off` }
    )

const limit = limitWhere(
    value => value >= 0,
    () => t`Must be 0 or more`
)

/**
 * The preset editor. Every setting but a limit may be left blank, which leaves
 * that field of the New server form alone when the preset is applied. Sizes are in GiB,
 * as the create form holds them.
 */
export const presetEditorSchema = z
    .object({
        name: z
            .string()
            .trim()
            .min(1, { error: () => t`Required` })
            .max(191, { error: () => t`Must be at most 191 characters` }),
        description: z
            .string()
            .trim()
            .max(191, { error: () => t`Must be at most 191 characters` }),
        placement: z.enum(['any', 'tags', 'node']),
        nodeTags: z.array(z.string()),
        nodeId: z.string(),
        storageId: z.string(),
        cpu: wholeFrom(1, 100000),
        memory: blankOr(
            value => value >= 0.125,
            () => t`Must be at least 128 MiB`
        ),
        disk: blankOr(
            value => value >= 1,
            () => t`Must be at least 1 GiB`
        ),
        disks: z.array(
            z.object({
                storageId: z.string().min(1, { error: () => t`Required` }),
                size: blankOr(
                    value => value >= 1,
                    () => t`Must be at least 1 GiB`
                ).refine(value => value !== '', { error: () => t`Required` }),
            })
        ),
        bandwidth: limit,
        speedLimit: limitWhere(
            value => value >= 1,
            () => t`Must be at least 1 MB/s`
        ),
        backupCount: limitWhere(
            value => Number.isInteger(value) && value >= 0,
            () => t`Must be a whole number, 0 or more`
        ),
        backupSize: limit,
        networkInterfaceId: z.string(),
        vlanTag: z.string(),
        addressesIpv4Count: wholeFrom(0, 100),
        addressesIpv6Count: wholeFrom(0, 100),
        deferredOsSelection: z.boolean(),
        imageGroupId: z.string(),
        imageUuid: z.string(),
        shouldStartOnCompletion: z.boolean(),
    })
    .superRefine((data, ctx) => {
        if (data.placement === 'tags' && data.nodeTags.length === 0) {
            ctx.addIssue({
                code: 'custom',
                path: ['nodeTags'],
                message: t`Add at least one tag`,
            })
        }
        if (data.placement === 'node' && !data.nodeId) {
            ctx.addIssue({
                code: 'custom',
                path: ['nodeId'],
                message: t`Required`,
            })
        }
    })

export type PresetEditorValues = z.input<typeof presetEditorSchema>

// ServerPresetController is served under both the panel (`/api/admin`) and
// Application (`/api/application`) prefixes, so Wayfinder emits URI-keyed
// dictionaries — reference the admin route explicitly.
const indexRoute = ServerPresetController.index['/api/admin/server-presets']
const storeRoute = ServerPresetController.store['/api/admin/server-presets']
const updateRoute =
    ServerPresetController.update['/api/admin/server-presets/{server_preset}']
const destroyRoute =
    ServerPresetController.destroy['/api/admin/server-presets/{server_preset}']

export const getServerPresets = async (): Promise<ServerPreset[]> => {
    const res = await apiFetch<DataResponse<unknown[]>>(indexRoute())

    return res.data.map(rawDataToServerPreset)
}

export const serverPresetQueries = {
    all: () => ['admin', 'server-presets'] as const,
    list: () =>
        queryOptions({
            queryKey: [...serverPresetQueries.all(), 'list'] as const,
            queryFn: getServerPresets,
        }),
}

export const useServerPresets = () => useQuery(serverPresetQueries.list())

/**
 * The wire shape of a preset's settings: snake_case, and with the keys the
 * admin left blank omitted rather than sent as null — the API stores exactly
 * what it is given, and a preset is meant to be partial.
 */
const settingsPayload = (settings: Partial<ServerPresetSettings>) => {
    const payload: Record<string, unknown> = {
        node_id: settings.nodeId,
        node_tags: settings.nodeTags,
        storage_id: settings.storageId,
        cpu: settings.cpu,
        memory: settings.memory,
        disk: settings.disk,
        bandwidth: settings.bandwidth,
        speed_limit: settings.speedLimit,
        backup_count: settings.backupCount,
        backup_size: settings.backupSize,
        disks: settings.disks?.map(disk => ({
            storage_id: disk.storageId,
            size: disk.size,
        })),
        network_interface_id: settings.networkInterfaceId,
        vlan_tag: settings.vlanTag,
        addresses_ipv4_count: settings.addressesIpv4Count,
        addresses_ipv6_count: settings.addressesIpv6Count,
        deferred_os_selection: settings.deferredOsSelection,
        image_group_uuid: settings.imageGroupUuid,
        image_uuid: settings.imageUuid,
        should_start_on_completion: settings.shouldStartOnCompletion,
    }

    return Object.fromEntries(
        Object.entries(payload).filter(([, value]) => value != null)
    )
}

export const createServerPreset = async (
    details: z.infer<typeof serverPresetSchema>,
    settings: Partial<ServerPresetSettings>
): Promise<ServerPreset> =>
    rawDataToServerPreset(
        (
            await apiFetch<DataResponse<unknown>>(storeRoute(), {
                body: { ...details, settings: settingsPayload(settings) },
            })
        ).data
    )

export const updateServerPreset = async (
    uuid: string,
    details: z.infer<typeof serverPresetSchema>,
    settings: Partial<ServerPresetSettings>
): Promise<ServerPreset> =>
    rawDataToServerPreset(
        (
            await apiFetch<DataResponse<unknown>>(updateRoute(uuid), {
                body: { ...details, settings: settingsPayload(settings) },
            })
        ).data
    )

export const deleteServerPreset = async (uuid: string): Promise<void> => {
    await apiFetch(destroyRoute(uuid))
}
