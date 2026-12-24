import { Storage } from '@/features/nodes/types.ts'
import { type MessageDescriptor, i18n } from '@lingui/core'
import { msg, t } from '@lingui/core/macro'

import type { Segment } from '@/components/ui/Progress'

/** What part of the storage a segment of its meter stands for. */
export type StorageSegmentId =
    | 'used'
    | 'servers'
    | 'backups'
    | 'untracked'
    | 'reserved'

/**
 * One reading of a storage's capacity, shared by the list row and the detail
 * modal so the two cannot disagree about the same storage.
 *
 * The figures come from the API, which already withholds `untracked` where the subtraction is not valid. Nothing
 * here recomputes that; this only decides how to draw it.
 */
export interface StorageCapacityView {
    /** Whether there are physical figures to show at all. */
    known: boolean
    total: number
    used: number
    percent: number
    /** What isn't written to, the reserve included. */
    free: number
    /** What the panel would still put on it. See `leftToAllocate`. */
    leftToAllocate: number | null
    /** Carved out of free space, so drawn at the end of the used run. */
    reserved: number
    /** Convoy's ledger: server disks + backups + ISOs, at the sizes given. */
    allocated: number
    /** How many times the storage's own size that is, once it passes it. */
    timesSize: number | null
    /**
     * Space on disk Convoy cannot account for. Null on thin and deduplicating
     * backends, where the ledger legitimately exceeds written bytes.
     */
    untracked: number | null
    isThin: boolean
    segments: (Segment & { id: StorageSegmentId })[]
}

const RESERVE_COLOR =
    'color-mix(in oklab, var(--muted-foreground) 35%, transparent)'

const pct = (part: number, total: number) =>
    total > 0 ? (part / total) * 100 : 0

/** From here on a storage shows up under Needs attention (OverviewService). */
const NEARLY_FULL = 85
const FULL = 95

/** How worrying a storage's used share is. */
export const usedTone = (percent: number): 'warning' | 'danger' | null =>
    percent >= FULL ? 'danger' : percent >= NEARLY_FULL ? 'warning' : null

/**
 * How many times a storage's size is allocated, to one decimal, or null while
 * it isn't more than its size. Never rounded down to 1, which would read as
 * "exactly its size".
 */
export const timesItsSize = (allocated: number, total: number) =>
    total > 0 && allocated > total
        ? Math.max(1.1, Math.round((allocated / total) * 10) / 10)
        : null

/**
 * What the panel would still put on the storage: what is free there now less
 * the reserve, and no more than its overallocation leaves. The API checks a new
 * disk against the same two (StorageCapacityService). Null when the node hasn't
 * said.
 */
export const leftToAllocate = (storage: Storage): number | null => {
    const left =
        storage.overallocate === null || storage.physicalTotal === null
            ? null
            : Math.max(
                  0,
                  Math.floor(
                      storage.physicalTotal * (1 + storage.overallocate / 100)
                  ) - storage.allocatedByConvoy
              )

    if (storage.freeForConvoy === null) return left

    return left === null
        ? storage.freeForConvoy
        : Math.min(left, storage.freeForConvoy)
}

/**
 * The fill for a store whose used space cannot be broken down.
 *
 * A backup-only store reads better in the backups color than the VM-disk one --
 * it is the same quantity the modal would color that way if it could split it.
 */
const solidColor = (storage: Storage, percent: number) => {
    const tone = usedTone(percent)

    if (tone) return `var(--${tone})`

    return storage.storesBackups && !storage.storesKvm
        ? 'var(--storage-backups)'
        : 'var(--storage-servers)'
}

export const storageCapacity = (storage: Storage): StorageCapacityView => {
    const allocated = storage.allocatedByConvoy

    const total = storage.physicalTotal ?? 0
    const used = storage.physicalUsed ?? 0
    const free = storage.physicalFree ?? 0
    const freeForConvoy = storage.freeForConvoy
    // The reserve is the part of free space Convoy will not touch. Derived
    // rather than read so it always agrees with the two numbers around it.
    const reserved =
        freeForConvoy !== null ? Math.max(0, free - freeForConvoy) : 0

    const base = {
        total,
        used,
        percent: pct(used, total),
        free,
        leftToAllocate: leftToAllocate(storage),
        reserved,
        allocated,
        timesSize: timesItsSize(allocated, total),
        untracked: storage.untracked,
        isThin: storage.isThin,
    }

    if (storage.capacitySource === 'unknown' || total <= 0) {
        return { ...base, known: false, segments: [] }
    }

    /*
     * One block rather than a breakdown whenever the per-consumer figures do
     * not fit inside what is written. They are provisioned sizes, so laying
     * them across a bar scaled to physical bytes overflows it and paints the
     * bar full at any usage. Thin and deduplicating backends always get the
     * block -- on a PBS datastore the two quantities are not even the same
     * kind of thing. A `dir` or NFS store gets it once its sparse qcow2 and
     * raw images are allocated more than they have written.
     */
    if (storage.isThin || allocated > used) {
        return {
            ...base,
            known: true,
            segments: [
                {
                    id: 'used',
                    label: t`Used`,
                    value: pct(used, total),
                    color: solidColor(storage, base.percent),
                },
                {
                    id: 'reserved',
                    label: t`Reserved (headroom)`,
                    value: pct(reserved, total),
                    color: RESERVE_COLOR,
                },
            ],
        }
    }

    return {
        ...base,
        known: true,
        segments: [
            {
                id: 'servers',
                label: t`Server disks`,
                value: pct(storage.usages.server, total),
                color: 'var(--storage-servers)',
            },
            {
                id: 'backups',
                label: t`Backups`,
                value: pct(storage.usages.backup, total),
                color: 'var(--storage-backups)',
            },
            {
                id: 'untracked',
                label: t`Untracked`,
                value: pct(storage.untracked ?? 0, total),
                color: 'var(--storage-untracked)',
            },
            {
                id: 'reserved',
                label: t`Reserved (headroom)`,
                value: pct(reserved, total),
                color: RESERVE_COLOR,
            },
        ],
    }
}

/**
 * Proxmox backend ids, under the names Proxmox itself uses for them.
 *
 * Deliberately not translated into plain English -- "Local folder" for `dir`
 * reads well right up until someone goes looking for it in the Proxmox UI and
 * finds nothing by that name. The label matches what the host calls it; the
 * explanation of what that means lives in a tooltip beside it.
 *
 * Unknown backends fall through to the raw id. An install can carry a plugin
 * Convoy has never heard of, and `foo` is more use than nothing.
 */
const BACKEND_LABELS: Record<string, MessageDescriptor | string> = {
    dir: msg`Directory`,
    btrfs: 'Btrfs',
    lvm: 'LVM',
    lvmthin: 'LVM-thin',
    zfspool: 'ZFS',
    zfs: 'ZFS over iSCSI',
    nfs: 'NFS',
    cifs: 'SMB/CIFS',
    glusterfs: 'GlusterFS',
    iscsi: 'iSCSI',
    iscsidirect: msg`iSCSI (direct)`,
    cephfs: 'CephFS',
    rbd: 'Ceph RBD',
    pbs: 'Proxmox Backup Server',
    esxi: 'ESXi',
}

/**
 * What each backend means in Proxmox, in one line.
 *
 * Not a definition of the technology -- everyone knows what a directory is. The
 * facts that change what an operator does next are whether the storage is local
 * to this node or shared across the cluster, and what it is allowed to hold.
 */
const BACKEND_HINTS: Record<string, MessageDescriptor> = {
    dir: msg`Local to this node. Stores everything as files, so it can hold any content type.`,
    btrfs: msg`Local to this node. File-based, with cheap snapshots.`,
    lvm: msg`Local block storage. Disk images only, no ISOs or backups.`,
    lvmthin: msg`Local block storage. Allocates on write, so servers can be given more than the pool holds.`,
    zfspool: msg`Local to this node. Allocates on write, with cheap snapshots.`,
    zfs: msg`Block storage from another machine over iSCSI.`,
    nfs: msg`A network share. Every node that mounts it sees the same files.`,
    cifs: msg`A network share over SMB. Every node that mounts it sees the same files.`,
    glusterfs: msg`A clustered filesystem, shared across nodes.`,
    iscsi: msg`Raw LUNs from a SAN. Disk images only.`,
    iscsidirect: msg`Raw LUNs from a SAN, used without LVM on top.`,
    cephfs: msg`Ceph filesystem, shared across the cluster. Holds ISOs and backups too.`,
    rbd: msg`Ceph block storage, shared across the cluster. Disk images only.`,
    pbs: msg`A Proxmox Backup Server. Backups only, deduplicated, so it stores far less than the backups add up to.`,
    esxi: msg`An ESXi datastore, for importing existing VMs.`,
}

export const backendHint = (type: string | null): string | null => {
    const hint = type === null ? undefined : BACKEND_HINTS[type]

    return hint ? i18n._(hint) : null
}

export const backendLabel = (type: string | null): string | null => {
    if (type === null) return null

    const label = BACKEND_LABELS[type] ?? type

    return typeof label === 'string' ? label : i18n._(label)
}
