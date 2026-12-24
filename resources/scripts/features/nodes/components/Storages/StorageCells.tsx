import {
    backendHint,
    backendLabel,
    storageCapacity,
    usedTone,
} from '@/features/nodes/storages/capacity.ts'
import { Storage } from '@/features/nodes/types.ts'
import { isolate } from '@/utils/bidi.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMediaQuery } from '@mantine/hooks'
import { IconDatabase } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'
import byteSize from 'byte-size'
import { ReactElement } from 'react'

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

const USED_FILL = { danger: 'bg-danger', warning: 'bg-warning' }

/** The Used meter's color: yellow when the storage is nearly full, then red. */
const usedFill = (percent: number) => {
    const tone = usedTone(percent)

    return tone ? USED_FILL[tone] : 'bg-chart-disk'
}

/** What "Allocated" counts, one hover away from the word and the figure. */
const AllocatedHint = ({
    openOnTap,
    children,
}: {
    openOnTap?: boolean
    children: ReactElement
}) => (
    <TooltipProvider>
        <Tooltip>
            <TooltipTrigger asChild openOnTap={openOnTap}>
                {children}
            </TooltipTrigger>
            <TooltipContent
                side={'bottom'}
                align={'end'}
                collisionPadding={8}
                className={'text-left'}
            >
                <Trans>
                    The disk sizes given to servers, plus backups and ISOs. A
                    thin storage can hand out more than it holds, because space
                    is only used once something is written.
                </Trans>
            </TooltipContent>
        </Tooltip>
    </TooltipProvider>
)

/** A label that sorts, or names a line on a phone, so a tap isn't the hint's. */
export const AllocatedLabel = () => (
    <AllocatedHint openOnTap={false}>
        <span>
            <Trans>Allocated</Trans>
        </span>
    </AllocatedHint>
)

/** "2.2× its size", for a storage with more allocated than it holds. */
export const TimesItsSize = ({ storage }: { storage: Storage }) => {
    const { i18n } = useLingui()
    const { timesSize } = storageCapacity(storage)

    if (timesSize === null) return null

    const times = i18n.number(timesSize)

    return (
        <AllocatedHint>
            <span
                tabIndex={0}
                className={
                    'text-hint text-warning-text decoration-edge focus-visible:shadow-focus cursor-help rounded-[3px] font-normal whitespace-nowrap underline decoration-dotted underline-offset-4 outline-none'
                }
            >
                <Trans>{times}× its size</Trans>
            </span>
        </AllocatedHint>
    )
}

/**
 * Server disks, backups and ISOs at the sizes they were given, which on a thin
 * storage can pass its own size. A phone's row says it in words, if there are any.
 */
export const StorageAllocated = ({ storage }: { storage: Storage }) => {
    const isPhone = useMediaQuery('(max-width: 639px)', false, {
        getInitialValueInEffect: false,
    })
    const { allocated, timesSize } = storageCapacity(storage)
    const size = formatBytes(allocated)

    if (isPhone) {
        if (allocated === 0) return null

        return (
            <span className={'tabular-nums'}>
                <Trans>{size} allocated</Trans>
                {timesSize !== null && (
                    <>
                        {', '}
                        <TimesItsSize storage={storage} />
                    </>
                )}
            </span>
        )
    }

    return allocated > 0 ? (
        <span className={'flex flex-col items-end tabular-nums'}>
            {size}
            <TimesItsSize storage={storage} />
        </span>
    ) : (
        <span className={'text-faint'}>
            <Trans>None</Trans>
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
                indicatorClassName={usedFill(view.percent)}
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

/** The rest of what Used shows. What is left to allocate is on the storage's page. */
export const StorageFree = ({ storage }: { storage: Storage }) => {
    const view = storageCapacity(storage)

    return view.known ? (
        <span className={'tabular-nums'}>{formatBytes(view.free)}</span>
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

    return view.known ? view.free : null
}

/** What the Allocated column sorts by. */
export const allocatedBytes = (storage: Storage) =>
    storageCapacity(storage).allocated
