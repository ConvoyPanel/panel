import { imageDefinitionQueries } from '@/features/images/definitions/api.ts'
import { provisionerFieldErrorMapping } from '@/features/provisioners/api.ts'
import { serverSchema } from '@/features/servers/admin/api.ts'
import type { ImageDefinition } from '@/types/image.ts'
import type { Node } from '@/types/node.ts'
import type { UseFormSetError } from 'react-hook-form'
import { z } from 'zod'

import { queryClient } from '@/lib/query-client.ts'

/** What the create form holds while it is being filled in. */
export type ServerFormInput = z.input<typeof serverSchema>

/** What it holds once it validates. */
export type ServerFormValues = z.output<typeof serverSchema>

const MIB = 1024 * 1024
const GIB = 1024 * MIB

/**
 * The quick dialog and the stepped page start from the same answers. Sizes are
 * in GiB; a limit at -1 is off (LimitField). The quick dialog takes everything
 * it does not ask for from here or from the preset.
 */
export const serverFormDefaults: ServerFormInput = {
    name: '',
    hostname: '',
    vmid: '',
    userId: '',
    nodeId: '',
    storageId: '',
    cpu: 1,
    memory: 1,
    disk: 10,
    // -1, not 0: a left-alone limit means "no ceiling", where 0 would hand the
    // server a zero quota and a NIC capped at zero.
    bandwidth: -1,
    speedLimit: -1,
    disks: [],
    backupCount: 0,
    backupSize: 0,
    networkInterfaceId: '',
    vlanTag: '',
    addressesIpv4Count: 1,
    addressesIpv6Count: 0,
    addressMode: 'auto',
    addresses: [],
    deferredOsSelection: false,
    shouldCreateVm: true,
    accountPassword: '',
    imageGroupId: '',
    imageUuid: '',
    provisionerFields: {},
    shouldStartOnCompletion: true,
    presetUuid: '',
    nodeAuto: true,
    nodeTags: [],
}

/** GiB to bytes, through whole MiB: Proxmox sizes memory in MiB. */
const gibToBytes = (gib: number) => Math.round(gib * 1024) * MIB

/** A limit in GiB as bytes, keeping -1 (off) as it is. */
export const limitToBytes = (gib: number) => (gib === -1 ? -1 : gibToBytes(gib))

/**
 * The validated form in the units `createServer` sends: bytes. An image and a
 * password only go with a build; toggling the install off leaves them in the
 * form in case it is toggled back.
 */
export const toCreateValues = (data: ServerFormValues): ServerFormValues => ({
    ...data,
    ...(data.deferredOsSelection || !data.shouldCreateVm
        ? { imageUuid: '', accountPassword: '' }
        : {}),
    memory: gibToBytes(data.memory),
    disk: gibToBytes(data.disk),
    bandwidth: limitToBytes(data.bandwidth),
    backupSize: limitToBytes(data.backupSize),
    disks: data.disks?.map(disk => ({
        ...disk,
        size: Math.round(disk.size * GIB),
    })),
})

/**
 * A hostname from the server's name, for the quick dialog, which does not ask
 * for one: lowercase, with anything outside letters, digits, dots and hyphens
 * turned into a hyphen.
 */
export const hostnameFrom = (name: string) =>
    name
        .trim()
        .toLowerCase()
        .replace(/[^a-z0-9.-]+/g, '-')
        .replace(/-{2,}/g, '-')
        .replace(/^[-.]+|[-.]+$/g, '')
        .slice(0, 191)

/** `8`, `1.5`: one decimal at most. */
export const formatAmount = (value: number) => `${Math.round(value * 10) / 10}`

/** A size the form holds in GiB, as the fields show it. */
export const formatGib = (gib: unknown) =>
    `${formatAmount(Number(gib) || 0)} GiB`

/**
 * The build in the form, said the way `describePresetSettings` says a preset:
 * `4 vCPU · 8 GiB RAM · 160 GiB disk`.
 */
export const describeBuild = ({
    cpu,
    memory,
    disk,
    disks,
}: {
    cpu: unknown
    memory: unknown
    disk: unknown
    disks?: unknown
}) => {
    const parts = [
        `${Number(cpu) || 0} vCPU`,
        `${formatGib(memory)} RAM`,
        `${formatGib(disk)} disk`,
    ]
    const extra = Array.isArray(disks) ? disks.length : 0

    if (extra > 0)
        parts.push(`${extra} extra ${extra === 1 ? 'disk' : 'disks'}`)

    return parts.join(' · ')
}

/** Memory a node can hand out: its own plus the overallocation it allows. */
export const nodeMemoryCeiling = (node: Node) =>
    node.memory * (1 + node.memoryOverallocate / 100)

/** vCPUs a node can hand out in all, or null when it sets no limit. */
const nodeCpuCeiling = (node: Node) =>
    node.cpuOverallocate === null
        ? null
        : Math.floor(node.cpuCount * (1 + node.cpuOverallocate / 100))

/**
 * The node the panel would pick for a build, by ServerPlacementResolver's
 * rules: taking servers, reachable, enough threads for the vCPU and room under
 * its vCPU limit, room for the memory on top of what is already allocated,
 * emptiest first.
 */
export const pickNode = (
    nodes: Node[],
    cpu: number,
    memoryBytes: number,
    tags: string[] = []
): Node | null =>
    nodes
        .filter(
            node => node.isAcceptingServers && node.status !== 'unreachable'
        )
        .filter(node => tags.every(tag => node.tags.includes(tag)))
        .map(node => {
            const ceiling = nodeMemoryCeiling(node)

            return { node, ceiling, free: ceiling - node.memoryAllocated }
        })
        .filter(({ node, free }) => {
            const cpuCeiling = nodeCpuCeiling(node)

            return (
                cpu <= node.cpuCount &&
                (cpuCeiling === null ||
                    node.cpuAllocated + cpu <= cpuCeiling) &&
                memoryBytes <= free
            )
        })
        .sort(
            (a, b) =>
                (b.ceiling > 0 ? b.free / b.ceiling : 0) -
                (a.ceiling > 0 ? a.free / a.ceiling : 0)
        )[0]?.node ?? null

/**
 * Why an image can't be built with this size, or null when it can. Disk is a
 * hard floor on the panel's side (ImageFitsStorage); memory and cores are the
 * image's stated minimums.
 */
export const imageNeeds = (
    image: ImageDefinition,
    { cpu, memory, disk }: { cpu: unknown; memory: unknown; disk: unknown }
): string | null => {
    if (!image.latestVersion) return 'No versions'

    const needs: string[] = []

    if (image.minimumCores != null && Number(cpu) < image.minimumCores) {
        needs.push(`${image.minimumCores} vCPU`)
    }
    if (
        image.minimumMemory != null &&
        Number(memory) * 1024 < image.minimumMemory
    ) {
        needs.push(`${formatGib(image.minimumMemory / 1024)} RAM`)
    }
    if (Number(disk) * GIB < image.latestVersion.minimumDisk) {
        needs.push(`${formatGib(image.latestVersion.minimumDisk / GIB)} disk`)
    }

    return needs.length > 0 ? `Needs ${needs.join(', ')}` : null
}

/** The chosen image, from the picker's cache. */
export const cachedImage = (
    groupUuid: string | undefined,
    uuid: string | undefined
): ImageDefinition | undefined =>
    groupUuid && uuid
        ? queryClient
              .getQueryData(imageDefinitionQueries.list(groupUuid, {}).queryKey)
              ?.find(image => image.uuid === uuid)
        : undefined

/**
 * Refuse an image the size can't run before the request goes out. The panel
 * only checks the disk, so a 1 GiB server would otherwise be built from an
 * image that says it needs 4.
 */
export const checkImageFits = (
    values: ServerFormInput,
    setError: UseFormSetError<ServerFormInput>
) => {
    if (values.deferredOsSelection || !values.shouldCreateVm) return true

    const image = cachedImage(values.imageGroupId, values.imageUuid)
    const needs = image ? imageNeeds(image, values) : null

    if (needs) setError('imageUuid', { type: 'manual', message: needs })

    return !needs
}

/** Server-side field names to the form's, for `handleFormErrors`. */
export const createErrorMapping = (
    error: unknown,
    disks: ServerFormInput['disks']
): Record<string, string> => {
    // Each secondary-disk field back to its field-array input, e.g.
    // `limits.disks.0.storage_id` to `disks.0.storageId`.
    const diskFieldMapping: Record<string, string> = {}
    disks?.forEach((_, i) => {
        diskFieldMapping[`limits.disks.${i}.storage_id`] =
            `disks.${i}.storageId`
        diskFieldMapping[`limits.disks.${i}.size`] = `disks.${i}.size`
    })

    return {
        'node_tags': 'nodeId',
        'limits.cpu': 'cpu',
        'limits.memory': 'memory',
        'limits.disk': 'disk',
        'limits.bandwidth': 'bandwidth',
        'limits.speed_limit': 'speedLimit',
        'limits.backups.count': 'backupCount',
        'limits.backups.size': 'backupSize',
        'limits.network_interface_id': 'networkInterfaceId',
        'limits.vlan_tag': 'vlanTag',
        'limits.addresses_ipv4_count': 'addressesIpv4Count',
        'limits.addresses_ipv6_count': 'addressesIpv6Count',
        'limits.addresses': 'addresses',
        ...diskFieldMapping,
        ...provisionerFieldErrorMapping(error),
    }
}

/** The 422's field errors, keyed the way the server sent them. */
export const serverErrors = (error: unknown): Record<string, string[]> =>
    (
        error as {
            response?: {
                status?: number
                data?: { errors?: Record<string, string[]> }
            }
        }
    )?.response?.status === 422
        ? ((
              error as {
                  response: { data: { errors?: Record<string, string[]> } }
              }
          ).response.data.errors ?? {})
        : {}

export type StepId = 'owner' | 'size' | 'network' | 'os' | 'review'

export interface Step {
    id: StepId
    label: string
    /** The fields Continue validates. */
    fields: string[]
}

export const steps: Step[] = [
    {
        id: 'owner',
        label: 'Owner and placement',
        fields: ['userId', 'name', 'hostname', 'nodeId', 'storageId', 'vmid'],
    },
    {
        id: 'size',
        label: 'Size and limits',
        fields: [
            'cpu',
            'memory',
            'disk',
            'bandwidth',
            'speedLimit',
            'backupCount',
            'backupSize',
            'disks',
        ],
    },
    {
        id: 'network',
        label: 'Network',
        fields: [
            'networkInterfaceId',
            'vlanTag',
            'addressesIpv4Count',
            'addressesIpv6Count',
            'addressMode',
            'addresses',
        ],
    },
    {
        id: 'os',
        label: 'Operating system',
        fields: [
            'deferredOsSelection',
            'shouldCreateVm',
            'shouldStartOnCompletion',
            'imageUuid',
            'accountPassword',
            'provisionerFields',
        ],
    },
    { id: 'review', label: 'Review', fields: [] },
]

/** The step a form field (`disks.0.size`, `provisionerFields.domain`) is on. */
export const stepOfField = (field: string): number => {
    const root = field.split('.')[0]!
    const index = steps.findIndex(step => step.fields.includes(root))

    return index === -1 ? 0 : index
}

/** The step a server-side error key (`limits.vlan_tag`) belongs to. */
export const stepOfServerError = (key: string): number => {
    if (
        key.startsWith('limits.network_interface_id') ||
        key.startsWith('limits.vlan_tag') ||
        key.startsWith('limits.addresses')
    ) {
        return 2
    }
    if (key.startsWith('limits.')) return 1
    if (
        [
            'name',
            'hostname',
            'user_id',
            'node_id',
            'node_tags',
            'storage_id',
            'vmid',
        ].includes(key)
    ) {
        return 0
    }

    return 3
}

/*
 * "More options" hands what the quick dialog holds to the stepped page. In
 * memory only: it carries the root password, which has no business in the
 * history state or storage.
 */
let draft: Partial<ServerFormInput> | null = null

export const stashServerDraft = (values: Partial<ServerFormInput>) => {
    draft = values
}

export const peekServerDraft = () => draft

export const clearServerDraft = () => {
    draft = null
}
