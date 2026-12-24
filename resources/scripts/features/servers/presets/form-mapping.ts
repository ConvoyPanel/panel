import { BYTES_PER_MB } from '@/features/bandwidth/overage-penalty'
import type { PresetEditorValues } from '@/features/servers/presets/api.ts'
import type { ServerPreset, ServerPresetSettings } from '@/types/server-preset'
import { plural, t } from '@lingui/core/macro'
import type { UseFormSetValue } from 'react-hook-form'

/**
 * The create form's shape as far as presets are concerned. Ids are strings
 * because that is what the pickers bind to; `imageGroupId` exists only to
 * filter the image list and is not part of the create payload.
 *
 * The form holds sizes in GiB and the speed in MB/s; a preset has bytes, so
 * both directions convert. -1 is no limit in the form, and in a preset for all
 * but the speed.
 */
/**
 * Where a preset puts a server: on any node, on a node carrying every one of
 * some tags, or on one node, which is the only case that can also name its
 * storage, bridge and extra disks.
 */
export type PresetPlacement = 'any' | 'tags' | 'node'

export interface PresetFormValues {
    /** The preset editor's own choice. The create form has none: see placementOf. */
    placement?: PresetPlacement
    nodeTags?: string[]
    /** The server's own. */
    tags?: string[]
    /** The create form's: whether the node is the panel's pick rather than the operator's. */
    nodeAuto?: boolean
    nodeId?: string
    storageId?: string
    cpu?: number | string
    memory?: number | string
    disk?: number | string
    bandwidth?: number | string
    speedLimit?: number | string
    disks?: { storageId?: string; size?: number | string }[]
    backupCount?: number | string
    backupSize?: number | string
    networkInterfaceId?: string
    vlanTag?: number | string | null
    addressesIpv4Count?: number | string
    addressesIpv6Count?: number | string
    deferredOsSelection?: boolean
    imageGroupId?: string
    imageUuid?: string
    shouldStartOnCompletion?: boolean
}

/** `''`, null and undefined all mean "the operator left this alone". */
const numberOrNull = (value: unknown): number | null => {
    if (value === '' || value == null) return null

    const parsed = Number(value)

    return Number.isFinite(parsed) ? parsed : null
}

const MIB = 1024 ** 2
const GIB = 1024 ** 3

/** The form's GiB as the preset's bytes, in whole MiB. */
const bytesOrNull = (gib: unknown): number | null => {
    const value = numberOrNull(gib)

    return value == null || value === -1
        ? value
        : Math.round(value * 1024) * MIB
}

/** The preset's bytes as the form's GiB. */
const toGib = (bytes: number | null | undefined): number | null =>
    bytes == null || bytes === -1
        ? (bytes ?? null)
        : Math.round((bytes / GIB) * 1000) / 1000

/** The form's MB/s as the preset's bytes a second, null for no limit. */
const speedFromForm = (speed: unknown): number | null | undefined => {
    const value = numberOrNull(speed)
    if (value == null) return undefined

    return value === -1 ? null : Math.round(value * BYTES_PER_MB)
}

/** And back. A preset without one leaves the field alone. */
const speedToForm = (speed: number | null | undefined): number | null => {
    if (speed === undefined) return null

    return speed === null ? -1 : speed / BYTES_PER_MB
}

const stringOrNull = (value: unknown): string | null =>
    typeof value === 'string' && value !== '' ? value : null

/**
 * The placement a form stands for. The create form says it with `nodeAuto`:
 * a node the panel picked is not a choice worth saving, the tags it picked by
 * are.
 */
const placementOf = (values: PresetFormValues): PresetPlacement => {
    if (values.placement) return values.placement
    if (values.nodeAuto === false && values.nodeId) return 'node'

    return (values.nodeTags?.length ?? 0) > 0 ? 'tags' : 'any'
}

/**
 * Read a preset out of the form as it currently stands.
 *
 * Identity — name, hostname, VMID, owner — and the account password are
 * deliberately not read: the first four are what makes a server that server,
 * and a password does not belong in a record meant to be reused.
 */
export const presetSettingsFromForm = (
    values: PresetFormValues
): ServerPresetSettings => {
    const placement = placementOf(values)
    const nodeId = placement === 'node' ? numberOrNull(values.nodeId) : null
    const nodeTags =
        placement === 'node'
            ? null
            : placement === 'tags'
              ? (values.nodeTags ?? [])
              : []

    // Storage, bridge and extra disks are ids that only mean something on the
    // node they were picked on, so without a node they are dropped rather than
    // saved as numbers pointing at another node's hardware.
    const disks =
        nodeId == null
            ? null
            : (values.disks
                  ?.map(disk => ({
                      storageId: numberOrNull(disk.storageId),
                      size: bytesOrNull(disk.size),
                  }))
                  .filter(
                      (disk): disk is { storageId: number; size: number } =>
                          disk.storageId != null && disk.size != null
                  ) ?? [])

    return {
        nodeId,
        nodeTags,
        tags: values.tags?.length ? values.tags : null,
        storageId: nodeId == null ? null : numberOrNull(values.storageId),
        limits: {
            cpu: numberOrNull(values.cpu),
            memory: bytesOrNull(values.memory),
            disk: bytesOrNull(values.disk),
            disks: disks && disks.length > 0 ? disks : null,
            bandwidth: bytesOrNull(values.bandwidth),
            speedLimit: speedFromForm(values.speedLimit),
            backups: {
                count: numberOrNull(values.backupCount),
                size: bytesOrNull(values.backupSize),
            },
            networkInterfaceId:
                nodeId == null ? null : numberOrNull(values.networkInterfaceId),
            vlanTag: nodeId == null ? null : numberOrNull(values.vlanTag),
            addressesIpv4Count: numberOrNull(values.addressesIpv4Count),
            addressesIpv6Count: numberOrNull(values.addressesIpv6Count),
        },
        deferredOsSelection: values.deferredOsSelection ?? null,
        imageGroupUuid: stringOrNull(values.imageGroupId),
        imageUuid: stringOrNull(values.imageUuid),
        shouldStartOnCompletion: values.shouldStartOnCompletion ?? null,
    }
}

/**
 * Write a preset back into the form.
 *
 * Only the settings the preset actually carries are written — a preset that
 * says nothing about backups leaves whatever is in the backup fields alone,
 * which is what lets one be applied over a half-filled form.
 */
export const applyPresetSettings = (
    settings: ServerPresetSettings,
    setValue: UseFormSetValue<any>
) => {
    const set = (name: string, value: unknown) => {
        if (value == null) return

        // `shouldDirty` so the fields a preset filled are submitted and read
        // back as the operator's own answers; `shouldValidate` so an
        // impossible combination surfaces now rather than at submit.
        setValue(name, value, { shouldDirty: true, shouldValidate: true })
    }

    // The node goes first: the storage, bridge and disk pickers all list
    // against it, so setting it last would leave them briefly querying the
    // node that was selected before.
    if (settings.nodeId != null) {
        // The last node's network means nothing on this one.
        setValue('networkInterfaceId', '')
        setValue('vlanTag', '')
    }
    set('nodeId', settings.nodeId?.toString())
    set('storageId', settings.storageId?.toString())
    // Tags leave the node to the panel, which picks among the nodes carrying
    // them; a node named outright is the operator's own choice.
    if (settings.nodeTags != null) {
        set('nodeTags', settings.nodeTags)
        set('nodeAuto', true)
    } else if (settings.nodeId != null) {
        set('nodeTags', [])
        set('nodeAuto', false)
    } else {
        // Tags only ever come from a preset, so the last one's go with it.
        set('nodeTags', [])
    }

    const { limits } = settings
    const { backups } = limits ?? {}

    set('cpu', limits?.cpu)
    set('memory', toGib(limits?.memory))
    set('disk', toGib(limits?.disk))
    set('bandwidth', toGib(limits?.bandwidth))
    set('speedLimit', speedToForm(limits?.speedLimit))
    set('backupCount', backups?.count)
    // Backups without a size said nothing about one. The form's own default is
    // 0, on which no backup fits.
    set(
        'backupSize',
        backups?.size == null && backups?.count ? -1 : toGib(backups?.size)
    )

    set(
        'disks',
        limits?.disks?.map(disk => ({
            storageId: disk.storageId.toString(),
            size: toGib(disk.size),
        }))
    )

    set('networkInterfaceId', limits?.networkInterfaceId?.toString())
    set('vlanTag', limits?.vlanTag?.toString())
    set('addressesIpv4Count', limits?.addressesIpv4Count)
    set('addressesIpv6Count', limits?.addressesIpv6Count)
    // A preset's counts are for automatic assignment, which hand-picked
    // addresses would otherwise override.
    if (
        limits?.addressesIpv4Count != null ||
        limits?.addressesIpv6Count != null
    ) {
        set('addressMode', 'auto')
    }

    set('deferredOsSelection', settings.deferredOsSelection)
    set('imageGroupId', settings.imageGroupUuid)
    set('imageUuid', settings.imageUuid)
    set('shouldStartOnCompletion', settings.shouldStartOnCompletion)
}

/**
 * A short human summary of what a preset will fill in, for the picker's second
 * line. Deliberately the resource shape rather than a field count — "2 vCPU ·
 * 2 GiB · 20 GiB" is what an admin recognizes a build by.
 */
export const describePresetSettings = ({
    limits,
}: ServerPresetSettings): string => {
    const parts: string[] = []

    if (limits?.cpu != null) parts.push(`${limits.cpu} vCPU`)
    if (limits?.memory != null) {
        const memory = Math.round((limits.memory / GIB) * 10) / 10

        parts.push(t`${memory} GiB RAM`)
    }
    if (limits?.disk != null) {
        const disk = Math.round((limits.disk / GIB) * 10) / 10

        parts.push(t`${disk} GiB disk`)
    }
    if (limits?.disks?.length) {
        const extra = limits.disks.length

        parts.push(
            plural(extra, { one: '# extra disk', other: '# extra disks' })
        )
    }

    return parts.length > 0 ? parts.join(' · ') : t`No resource limits saved`
}

/** Where a preset puts a server, for the presets table. */
export const describePresetPlacement = (settings: ServerPresetSettings) => {
    if (settings.nodeId != null) return t`One node`
    if (settings.nodeTags?.length) {
        const tags = settings.nodeTags.join(', ')

        return t`Tagged ${tags}`
    }

    return t`Any node`
}

/** The preset editor's answers, read from a saved preset. */
export const presetFormValues = (
    preset: Pick<ServerPreset, 'name' | 'description' | 'settings'> | null
): PresetEditorValues => {
    const settings = preset?.settings
    const limits = settings?.limits
    const text = (value: number | null | undefined) =>
        value == null ? '' : String(value)
    // A limit nobody set is off, except that a saved preset without a number
    // of backups gives none.
    const limit = (value: number | null | undefined, unset = '-1') =>
        value == null ? unset : String(value)

    return {
        name: preset?.name ?? '',
        description: preset?.description ?? '',
        placement:
            settings?.nodeId != null
                ? 'node'
                : settings?.nodeTags?.length
                  ? 'tags'
                  : 'any',
        nodeTags: settings?.nodeTags ?? [],
        tags: settings?.tags ?? [],
        nodeId: text(settings?.nodeId),
        storageId: text(settings?.storageId),
        cpu: text(limits?.cpu),
        memory: text(toGib(limits?.memory)),
        disk: text(toGib(limits?.disk)),
        disks:
            limits?.disks?.map(disk => ({
                storageId: String(disk.storageId),
                size: String(toGib(disk.size)),
            })) ?? [],
        bandwidth: limit(toGib(limits?.bandwidth)),
        speedLimit: limit(speedToForm(limits?.speedLimit)),
        backupCount: limit(limits?.backups?.count, settings ? '0' : '-1'),
        backupSize: limit(toGib(limits?.backups?.size)),
        networkInterfaceId: text(limits?.networkInterfaceId),
        vlanTag: text(limits?.vlanTag),
        addressesIpv4Count: text(limits?.addressesIpv4Count),
        addressesIpv6Count: text(limits?.addressesIpv6Count),
        deferredOsSelection: settings?.deferredOsSelection ?? false,
        imageGroupId: settings?.imageGroupUuid ?? '',
        imageUuid: settings?.imageUuid ?? '',
        shouldStartOnCompletion: settings?.shouldStartOnCompletion ?? true,
    }
}
