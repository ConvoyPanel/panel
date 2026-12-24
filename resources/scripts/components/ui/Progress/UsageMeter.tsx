import { cn } from '@/utils'
import { ReactNode } from 'react'

import LinearProgressBar from './LinearProgressBar.tsx'

/** From which percentage a limit is close, and from which it is reached. */
export const USAGE_NEAR = 80
export const USAGE_FULL = 100

interface Props {
    /** The figure, formatted ("1.4 TiB"). */
    value: ReactNode
    /** After the figure: what it is out of ("of 2 TiB this month"). */
    of?: ReactNode
    /** The other end of the figure's line ("614 GiB left"). */
    aside?: ReactNode
    /** 0 to 100 and over. Left out, there is no bar: nothing to measure against. */
    percent?: number
    /** Names the bar for screen readers. */
    label?: string
    /** Under the bar, spread across it. On a phone they wrap. */
    notes?: ReactNode[]
}

/**
 * One amount against its limit, across a whole card: the figure and what is
 * left on one line, the bar, and the small print under it.
 *
 * The bar is gray, yellow from 80% and red once the limit is reached, when the
 * figure is red too. Gray and not a series color: beside yellow and red, a
 * graph's orange would read as a warning on a normal day.
 */
const UsageMeter = ({
    value,
    of,
    aside,
    percent,
    label,
    notes = [],
}: Props) => {
    const isFull = percent !== undefined && percent >= USAGE_FULL

    return (
        <div className={'flex flex-col gap-2 tabular-nums'}>
            <div className={'flex items-baseline justify-between gap-4'}>
                <p className={'flex min-w-0 flex-wrap items-baseline gap-x-2'}>
                    <span
                        className={cn(
                            'text-figure whitespace-nowrap',
                            isFull ? 'text-danger-text' : 'text-foreground'
                        )}
                    >
                        {value}
                    </span>
                    {of && (
                        <span className={'text-muted-foreground'}>{of}</span>
                    )}
                </p>
                {aside && (
                    <span className={'text-foreground whitespace-nowrap'}>
                        {aside}
                    </span>
                )}
            </div>
            {percent !== undefined && (
                <LinearProgressBar
                    value={Math.min(100, percent)}
                    indicatorClassName={
                        isFull
                            ? 'bg-danger'
                            : percent >= USAGE_NEAR
                              ? 'bg-warning'
                              : 'bg-muted-foreground'
                    }
                    aria-label={label}
                />
            )}
            {notes.length > 0 && (
                <div
                    className={
                        'text-hint text-muted-foreground flex flex-wrap justify-between gap-x-4'
                    }
                >
                    {notes.map((note, index) => (
                        <span key={index}>{note}</span>
                    ))}
                </div>
            )}
        </div>
    )
}

export default UsageMeter
