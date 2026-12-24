import { BYTES_PER_MB } from '@/features/bandwidth/overage-penalty.ts'
import {
    serverIdentityFields,
    serverLimitFields,
} from '@/features/servers/admin/api.ts'
import { limitToBytes } from '@/features/servers/components/admin/Create/form.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { z } from 'zod'

import {
    type ImportAddress,
    type ImportPayload,
    type ImportPreview,
    claimsAddress,
} from './api'

export const importSchema = z.object({
    ...serverIdentityFields,
    ...serverLimitFields,
})

export type ImportFormInput = z.input<typeof importSchema>
export type ImportFormValues = z.output<typeof importSchema>

/** The create form's limits: -1 is off, so nothing is capped by default. */
export const importFormDefaults: ImportFormInput = {
    userId: '',
    name: '',
    hostname: '',
    tags: [],
    bandwidth: -1,
    speedLimit: -1,
    backupCount: 0,
    backupSize: 0,
}

export const importSteps = [
    {
        id: 'guest',
        label: msg({ message: 'Guest', context: 'virtual machine' }),
        fields: [],
    },
    {
        id: 'details',
        label: msg`Details`,
        fields: [
            'userId',
            'name',
            'hostname',
            'tags',
            'bandwidth',
            'speedLimit',
            'backupCount',
            'backupSize',
        ],
    },
    { id: 'network', label: msg`Network`, fields: [] },
    { id: 'review', label: msg`Review`, fields: [] },
] as const satisfies {
    id: string
    label: MessageDescriptor
    fields: (keyof ImportFormInput)[]
}[]

export const GUEST = 0
export const DETAILS = 1
export const NETWORK = 2
export const REVIEW = 3

/** What the admin decided on the Network step. */
export interface Decisions {
    /** Addresses to take off the guest. */
    removed: string[]
    /** The block picked for an address more than one block covers, by IP. */
    blocks: Record<string, number>
    /** NICs past net0 the admin agreed to remove. */
    interfaces: string[]
}

export const noDecisions: Decisions = {
    removed: [],
    blocks: {},
    interfaces: [],
}

/** The block an ambiguous address was put in, if one was picked. */
export const pickedBlock = (address: ImportAddress, decisions: Decisions) =>
    address.candidates.find(
        candidate => candidate.id === decisions.blocks[address.ip]
    ) ?? null

export const isAddressSettled = (
    address: ImportAddress,
    decisions: Decisions
) =>
    decisions.removed.includes(address.ip) ||
    claimsAddress(address.verdict) ||
    (address.verdict === 'ambiguous' &&
        pickedBlock(address, decisions) !== null)

/** The guest has no network card. It can be imported once its addresses are removed. */
export const hasNoBridge = (preview: ImportPreview) => preview.bridge === null

export const isBridgeSettled = (preview: ImportPreview) =>
    preview.networkInterfaceId !== null || hasNoBridge(preview)

export const isVlanSettled = (preview: ImportPreview) =>
    preview.vlanTag === null || preview.isInterfaceVlanAware

/** Every row on the Network step has its check. */
export const isNetworkSettled = (
    preview: ImportPreview,
    decisions: Decisions
) =>
    isBridgeSettled(preview) &&
    isVlanSettled(preview) &&
    preview.addresses.every(address => isAddressSettled(address, decisions)) &&
    preview.extraInterfaces.every(name => decisions.interfaces.includes(name))

/** Where a claimed address ends up, or null when it is removed. */
export const landsIn = (address: ImportAddress, decisions: Decisions) => {
    if (decisions.removed.includes(address.ip)) return null
    if (address.verdict === 'ambiguous') return pickedBlock(address, decisions)

    return address.block
}

export const toImportPayload = (
    values: ImportFormValues,
    preview: ImportPreview,
    decisions: Decisions
): ImportPayload => ({
    userId: Number(values.userId),
    name: values.name,
    hostname: values.hostname,
    tags: values.tags,
    bandwidth: limitToBytes(values.bandwidth),
    // -1 (uncapped) is stored as a null column.
    speedLimit:
        values.speedLimit === -1
            ? null
            : Math.round(values.speedLimit * BYTES_PER_MB),
    backupCount: values.backupCount,
    backupSize: limitToBytes(values.backupSize),
    digest: preview.digest,
    addresses: preview.addresses.map(address =>
        decisions.removed.includes(address.ip)
            ? { ip: address.ip, decision: 'remove' }
            : {
                  ip: address.ip,
                  decision: 'claim',
                  addressBlockId:
                      address.verdict === 'ambiguous'
                          ? (decisions.blocks[address.ip] ?? null)
                          : null,
              }
    ),
    removeInterfaces: preview.extraInterfaces.filter(name =>
        decisions.interfaces.includes(name)
    ),
})

/** The import request's error keys that belong to the Details step. */
export const detailsErrorMapping: Record<string, keyof ImportFormInput> = {
    'user_id': 'userId',
    'name': 'name',
    'hostname': 'hostname',
    'tags': 'tags',
    'limits.bandwidth': 'bandwidth',
    'limits.speed_limit': 'speedLimit',
    'limits.backups.count': 'backupCount',
    'limits.backups.size': 'backupSize',
}

/** A name Convoy accepts (40 characters at most), from the guest's own. */
export const nameFromGuest = (name: string | null, vmid: number) =>
    (name ?? `vm-${vmid}`).slice(0, 40)

/** The network address of `ip/prefix`, for prefilling a new block. */
export const networkAddress = (ip: string, prefix: number): string => {
    if (!ip.includes(':')) {
        const value = ip
            .split('.')
            .reduce((total, octet) => total * 256 + Number(octet), 0)
        const size = 2 ** (32 - Math.min(Math.max(prefix, 0), 32))
        const base = Math.floor(value / size) * size

        return [24, 16, 8, 0]
            .map(shift => Math.floor(base / 2 ** shift) % 256)
            .join('.')
    }

    const [head = '', tail = ''] = ip.split('::')
    const left = head ? head.split(':') : []
    const right = tail ? tail.split(':') : []
    const groups = ip.includes('::')
        ? [
              ...left,
              ...Array(8 - left.length - right.length).fill('0'),
              ...right,
          ]
        : left
    const value = groups.reduce(
        (total, group) => (total << 16n) + BigInt(parseInt(group || '0', 16)),
        0n
    )
    const bits = BigInt(128 - Math.min(Math.max(prefix, 0), 128))
    const base = (value >> bits) << bits
    const hex = Array.from({ length: 8 }, (_, index) =>
        ((base >> BigInt((7 - index) * 16)) & 0xffffn).toString(16)
    )

    // The longest run of zero groups becomes `::`.
    let best = { start: -1, length: 0 }
    for (let start = 0; start < 8; start++) {
        let length = 0
        while (start + length < 8 && hex[start + length] === '0') length++
        if (length > best.length) best = { start, length }
    }
    if (best.length < 2) return hex.join(':')

    return `${hex.slice(0, best.start).join(':')}::${hex.slice(best.start + best.length).join(':')}`
}
