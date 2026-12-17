import type { ServerPresetSettings } from '@/types/server-preset'
import type { UseFormSetValue } from 'react-hook-form'

/**
 * The create form's shape as far as presets are concerned. Ids are strings
 * because that is what the pickers bind to; `imageGroupId` exists only to
 * filter the image list and is not part of the create payload.
 *
 * The form holds memory, disk, bandwidth and backup storage in GiB; a preset
 * stores them in MiB (ServerPresetSettingsData), so both directions convert.
 * -1 (no limit) passes through either way.
 */
export interface PresetFormValues {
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
    shouldCreateVm?: boolean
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

/** The form's GiB as the preset's MiB. */
const mibOrNull = (gib: unknown): number | null => {
    const value = numberOrNull(gib)

    return value == null || value === -1 ? value : Math.round(value * 1024)
}

/** The preset's MiB as the form's GiB, to the nearest MiB. */
const toGib = (mib: number | null): number | null =>
    mib == null || mib === -1 ? mib : Math.round((mib / 1024) * 1000) / 1000

const stringOrNull = (value: unknown): string | null =>
    typeof value === 'string' && value !== '' ? value : null

/**
 * Read a preset out of the form as it currently stands.
 *
 * Identity — name, hostname, VMID, owner — and the account password are
 * deliberately not read: the first four are what makes a server that server,
 * and a password does not belong in a record meant to be reused.
 */
export const presetSettingsFromForm = (
    values: PresetFormValues
): Partial<ServerPresetSettings> => {
    const nodeId = numberOrNull(values.nodeId)

    // Storage, bridge and extra disks are ids that only mean something on the
    // node they were picked on, so without a node they are dropped rather than
    // saved as numbers pointing at another node's hardware.
    const disks =
        nodeId == null
            ? null
            : (values.disks
                  ?.map(disk => ({
                      storageId: numberOrNull(disk.storageId),
                      size: numberOrNull(disk.size),
                  }))
                  .filter(
                      (disk): disk is { storageId: number; size: number } =>
                          disk.storageId != null && disk.size != null
                  ) ?? [])

    return {
        nodeId,
        storageId: nodeId == null ? null : numberOrNull(values.storageId),
        cpu: numberOrNull(values.cpu),
        memory: mibOrNull(values.memory),
        disk: mibOrNull(values.disk),
        bandwidth: mibOrNull(values.bandwidth),
        speedLimit: numberOrNull(values.speedLimit),
        backupCount: numberOrNull(values.backupCount),
        backupSize: mibOrNull(values.backupSize),
        disks: disks && disks.length > 0 ? disks : null,
        networkInterfaceId:
            nodeId == null ? null : numberOrNull(values.networkInterfaceId),
        vlanTag: nodeId == null ? null : numberOrNull(values.vlanTag),
        addressesIpv4Count: numberOrNull(values.addressesIpv4Count),
        addressesIpv6Count: numberOrNull(values.addressesIpv6Count),
        deferredOsSelection: values.deferredOsSelection ?? null,
        shouldCreateVm: values.shouldCreateVm ?? null,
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
    set('nodeId', settings.nodeId?.toString())
    set('storageId', settings.storageId?.toString())

    set('cpu', settings.cpu)
    set('memory', toGib(settings.memory))
    set('disk', toGib(settings.disk))
    set('bandwidth', toGib(settings.bandwidth))
    set('speedLimit', settings.speedLimit)
    set('backupCount', settings.backupCount)
    set('backupSize', toGib(settings.backupSize))

    set(
        'disks',
        settings.disks?.map(disk => ({
            storageId: disk.storageId.toString(),
            size: disk.size,
        }))
    )

    set('networkInterfaceId', settings.networkInterfaceId?.toString())
    set('vlanTag', settings.vlanTag?.toString())
    set('addressesIpv4Count', settings.addressesIpv4Count)
    set('addressesIpv6Count', settings.addressesIpv6Count)
    // A preset's counts are for automatic assignment, which hand-picked
    // addresses would otherwise override.
    if (
        settings.addressesIpv4Count != null ||
        settings.addressesIpv6Count != null
    ) {
        set('addressMode', 'auto')
    }

    set('deferredOsSelection', settings.deferredOsSelection)
    set('shouldCreateVm', settings.shouldCreateVm)
    set('imageGroupId', settings.imageGroupUuid)
    set('imageUuid', settings.imageUuid)
    set('shouldStartOnCompletion', settings.shouldStartOnCompletion)
}

/**
 * A short human summary of what a preset will fill in, for the picker's second
 * line. Deliberately the resource shape rather than a field count — "2 vCPU ·
 * 2 GiB · 20 GiB" is what an admin recognises a build by.
 */
export const describePresetSettings = (
    settings: ServerPresetSettings
): string => {
    const parts: string[] = []

    if (settings.cpu != null) parts.push(`${settings.cpu} vCPU`)
    if (settings.memory != null)
        parts.push(`${Math.round((settings.memory / 1024) * 10) / 10} GiB RAM`)
    if (settings.disk != null)
        parts.push(`${Math.round((settings.disk / 1024) * 10) / 10} GiB disk`)
    if (settings.disks?.length)
        parts.push(
            `${settings.disks.length} extra ${settings.disks.length === 1 ? 'disk' : 'disks'}`
        )

    return parts.length > 0 ? parts.join(' · ') : 'No resource limits saved'
}
