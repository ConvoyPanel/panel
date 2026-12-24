import {
    type BackupQuota as Quota,
    useBackupQuota,
} from '@/features/servers/backups/api.ts'
import { cn } from '@/utils'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import byteSize from 'byte-size'

import { LinearProgressBar } from '@/components/ui/Progress'
import Skeleton from '@/components/ui/Skeleton.tsx'

const formatBytes = (bytes: number) => {
    const { value, unit } = byteSize(bytes, { units: 'iec', precision: 1 })

    return `${value} ${unit}`
}

const percentage = (used: number, limit: number) =>
    limit > 0 ? Math.min(100, (used / limit) * 100) : 100

interface MeterProps {
    label: string
    figure: string
    /** Null when nothing bounds the figure, which leaves the bar out. */
    percent: number | null
    /** The fill's color while there is room. */
    fill: string
    isExhausted?: boolean
}

/**
 * One quota as a label, its figure and a meter under them, 150px wide
 * (Backups board), or the toolbar's width on a phone. An allowance with no
 * limit has no ratio to draw, so its bar is left out rather than drawn empty;
 * the space stays so the two quotas line up.
 */
const Meter = ({ label, figure, percent, fill, isExhausted }: MeterProps) => (
    <div className='flex w-full flex-col gap-1.5 sm:w-[150px] sm:shrink-0'>
        <div className='text-hint flex items-baseline justify-between gap-3 whitespace-nowrap'>
            <span className='text-muted-foreground'>{label}</span>
            <span
                className={cn(
                    'text-foreground font-medium tabular-nums',
                    isExhausted && 'text-danger-text'
                )}
            >
                {figure}
            </span>
        </div>
        {percent === null ? (
            <span aria-hidden className='h-1' />
        ) : (
            <LinearProgressBar
                value={percent}
                aria-label={`${label}: ${figure}`}
                indicatorClassName={isExhausted ? 'bg-danger' : fill}
            />
        )}
    </div>
)

const countMeter = (quota: Quota): MeterProps => {
    const base = { label: t`Backups`, fill: 'bg-chart-cpu' }

    if (quota.isCountUnlimited) {
        return { ...base, figure: t`Unlimited`, percent: null }
    }

    const { count, countLimit } = quota

    // Lowered to none under existing backups. "1 of 0" isn't a share of
    // anything; the notice on the page says no more can be made.
    if (quota.isUnavailable) {
        return { ...base, figure: String(count), percent: null }
    }

    // One lowered under existing backups still reads "3 of 2", full.
    return {
        ...base,
        figure: t`${count} of ${countLimit}`,
        percent: percentage(count, countLimit),
        isExhausted: quota.isAtCountLimit,
    }
}

const sizeMeter = (quota: Quota): MeterProps => {
    const base = { label: t`Storage`, fill: 'bg-chart-disk' }

    if (quota.isSizeUnlimited) {
        return { ...base, figure: t`Unlimited`, percent: null }
    }

    if (!quota.hasSizeLimit) {
        return { ...base, figure: t`None`, percent: null }
    }

    const free = quota.sizeLimit - quota.size
    const freeSize = formatBytes(free)

    return {
        ...base,
        figure: free > 0 ? t`${freeSize} free` : t`Full`,
        percent: percentage(quota.size, quota.sizeLimit),
        isExhausted: free <= 0,
    }
}

/**
 * The backup quota beside the page's Create backup: how many backups are
 * used of the allowance, and how much storage is left (Backups board). Side
 * by side in the toolbar's 34px row; stacked on a phone, where two 150px
 * meters and the button do not fit on one line.
 */
const BackupQuota = ({ isLoading }: { isLoading: boolean }) => {
    const quota = useBackupQuota()

    if (!quota && !isLoading) return null

    const isFull =
        !!quota &&
        ((quota.isAtCountLimit && quota.countLimit > 0) ||
            (quota.isAtSizeLimit && quota.hasSizeLimit))

    return (
        <div className='flex w-full flex-col gap-3 sm:h-[34px] sm:w-auto sm:flex-row sm:items-center sm:gap-5'>
            {quota ? (
                <>
                    <Meter {...countMeter(quota)} />
                    <Meter {...sizeMeter(quota)} />
                </>
            ) : (
                // A meter's label, bar and the space between them.
                [0, 1].map(index => (
                    <Skeleton
                        key={index}
                        className='h-[30px] w-full sm:w-[150px]'
                    />
                ))
            )}
            {/* The button says it in a tooltip, which a finger can't open. */}
            {isFull && (
                <p className='text-hint text-muted-foreground'>
                    <Trans>Delete a backup to make room.</Trans>
                </p>
            )}
        </div>
    )
}

export default BackupQuota
