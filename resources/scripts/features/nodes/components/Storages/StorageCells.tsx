import {
    backendHint,
    backendLabel,
    storageCapacity,
} from '@/features/nodes/storages/capacity.ts'
import { Storage } from '@/features/nodes/types.ts'
import { isolate } from '@/utils/bidi.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconDatabase } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'
import byteSize from 'byte-size'

import { formatDayTime } from '@/lib/dates.ts'

import { Tag } from '@/components/ui/Badge'
import { LinearProgressBar } from '@/components/ui/Progress'
import { StatusDot } from '@/components/ui/Status'
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/Tooltip'

/**
 * The cells a storage list is built from, shared by the inventory
 * (/admin/storage) and a node's Storages tab so the two read the same.
 */

export const formatBytes = (bytes: number) => {
    const { value, unit } = byteSize(bytes, { units: 'iec', precision: 1 })

    return `${value} ${unit}`
}

/** The storage's mark: a database glyph on a neutral tile (Nodes board). */
const StorageGlyph = () => (
    <span
        aria-hidden
        className={
            'bg-hover text-muted-foreground grid size-6 shrink-0 place-items-center rounded-[5px]'
        }
    >
        <IconDatabase className={'size-4'} stroke={1.75} />
    </span>
)

export const storageTitle = (storage: Storage) =>
    storage.displayName ?? storage.name

/**
 * Says so when Proxmox can't read the storage: anywhere, or on some of its
 * nodes, which it then names. On a node's own page only that node counts.
 */
export const StorageOffline = ({
    storage,
    nodeId,
}: {
    storage: Storage
    nodeId?: number
}) => {
    const { t, i18n } = useLingui()
    const offlineOn = storage.offlineOn.filter(
        node => nodeId === undefined || node.id === nodeId
    )

    if (offlineOn.length === 0) return null

    const names = new Intl.ListFormat(i18n.locale).format(
        offlineOn.map(node => isolate(node.name))
    )
    const isEverywhere =
        nodeId !== undefined || offlineOn.length >= storage.sharedWith.length

    return (
        <StatusDot tone={'danger'} strong className={'shrink-0'}>
            {isEverywhere ? t`Offline` : t`Offline on ${names}`}
        </StatusDot>
    )
}

export const StorageName = ({
    storage,
    nodeId,
}: {
    storage: Storage
    nodeId?: number
}) => (
    <span className={'flex min-w-0 items-center gap-2.5'}>
        <StorageGlyph />
        <Link
            className={
                'text-foreground truncate font-medium underline-offset-4 hover:underline'
            }
            to={'/admin/storage/$storageId'}
            params={{ storageId: String(storage.id) }}
        >
            {storageTitle(storage)}
        </Link>
        <StorageOffline storage={storage} nodeId={nodeId} />
    </span>
)

/**
 * The backend under the name Proxmox uses for it, so it matches what the host
 * calls it, with what that means one hover away. Thin and shared stores are
 * tagged: both change how its figures read.
 */
export const StorageType = ({ storage }: { storage: Storage }) => {
    const label = backendLabel(storage.pveType)
    const hint = backendHint(storage.pveType)

    if (!label) return null

    return (
        <span className={'flex items-center gap-2 whitespace-nowrap'}>
            {hint ? (
                <TooltipProvider>
                    <Tooltip>
                        <TooltipTrigger
                            className={
                                'decoration-edge cursor-help underline decoration-dotted underline-offset-4'
                            }
                        >
                            {label}
                        </TooltipTrigger>
                        <TooltipContent className={'max-w-64'}>
                            {hint}
                        </TooltipContent>
                    </Tooltip>
                </TooltipProvider>
            ) : (
                label
            )}
            {/* LVM-thin says so in its name. */}
            {storage.isThin && storage.pveType !== 'lvmthin' && (
                <Tag>
                    {storage.pveType === 'pbs' ? (
                        <Trans>deduplicating</Trans>
                    ) : (
                        <Trans>thin</Trans>
                    )}
                </Tag>
            )}
            {storage.isPveShared && (
                <Tag>
                    <Trans>shared</Trans>
                </Tag>
            )}
        </span>
    )
}

/**
 * Used against total, as a meter and the two figures (the Nodes list's
 * Memory column). A store Proxmox could not read shows a dash, not an empty
 * bar: an empty bar says "nothing in use", which is a different claim.
 */
export const StorageUsage = ({ storage }: { storage: Storage }) => {
    const { t } = useLingui()
    const view = storageCapacity(storage)

    if (!view.known) {
        return (
            <span className={'text-faint'}>
                <Trans>Unknown</Trans>
            </span>
        )
    }

    const name = isolate(storageTitle(storage))
    const percent = Math.round(view.percent)
    const used = formatBytes(view.used)
    const total = formatBytes(view.total)

    return (
        <span className={'flex items-center gap-2.5'}>
            <LinearProgressBar
                value={Math.min(view.percent, 100)}
                aria-label={t`${name}: ${percent}% used`}
                className={'w-16 shrink-0'}
                indicatorClassName={
                    view.percent >= 90 ? 'bg-danger' : 'bg-chart-disk'
                }
            />
            <span
                className={
                    'text-hint text-muted-foreground whitespace-nowrap tabular-nums'
                }
            >
                <Trans>
                    <span className={'text-foreground'}>{used}</span> of {total}
                </Trans>
                {!storage.online && storage.observedAt && (
                    <span className={'text-warning-text block'}>
                        <Trans>
                            as of {formatDayTime(new Date(storage.observedAt))}
                        </Trans>
                    </span>
                )}
            </span>
        </span>
    )
}

/** What a new disk may still take: physical free less the reserve. */
export const StorageFree = ({ storage }: { storage: Storage }) => {
    const view = storageCapacity(storage)

    return view.known && view.freeForConvoy !== null ? (
        <span className={'tabular-nums'}>
            {formatBytes(view.freeForConvoy)}
        </span>
    ) : (
        <span className={'text-faint'}>
            <Trans>Unknown</Trans>
        </span>
    )
}

/** Fullest first, unreadable last, so both lists keep one order. */
export const byFullness = (left: Storage, right: Storage) => {
    const a = storageCapacity(left)
    const b = storageCapacity(right)

    if (a.known !== b.known) return a.known ? -1 : 1

    return b.percent - a.percent
}

/** What the Used column sorts by: the share its meter draws, if it can be read. */
export const usedShare = (storage: Storage) => {
    const view = storageCapacity(storage)

    return view.known ? view.percent : null
}

/** What the Free column sorts by, null where it reads Unknown. */
export const freeBytes = (storage: Storage) => {
    const view = storageCapacity(storage)

    return view.known ? view.freeForConvoy : null
}
