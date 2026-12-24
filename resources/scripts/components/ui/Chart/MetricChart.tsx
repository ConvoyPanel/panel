import { cn } from '@/utils'
import { t } from '@lingui/core/macro'
import {
    type CSSProperties,
    type PointerEvent,
    type ReactNode,
    memo,
    useContext,
    useEffect,
    useMemo,
    useRef,
} from 'react'

import Skeleton from '@/components/ui/Skeleton.tsx'

import ChartSummary from './ChartSummary.tsx'
import type { ChartAxis } from './axis.ts'
import { ChartHoverContext, useChartHover } from './hover.ts'

export interface MetricChartSeries {
    /** Names the series in the legend and the readout. */
    label: string
    /** One value per timestamp. A missing sample breaks the line. */
    values: number[]
}

export interface MetricChartProps {
    label: ReactNode
    /** The current figure, already formatted ("5.1"). */
    value?: ReactNode
    /** Set smaller than the figure, straight after it ("GiB"). */
    unit?: ReactNode
    /** What the figure is out of ("of 8 GiB", "Unmetered"). */
    capacity?: ReactNode
    /** A series color, e.g. `var(--chart-cpu)`. */
    color: string
    timestamps: Date[]
    /**
     * One series, or two for a pair such as read and write. The second is drawn
     * as a lighter dashed line without a fill, and only a pair gets a legend.
     */
    series: MetricChartSeries[]
    axis: ChartAxis
    /** A value in the hover readout. */
    formatValue: (value: number) => string
    /** The times along the bottom. */
    formatTime: (time: Date) => string
    /** The time at the top of the hover readout. Defaults to `formatTime`. */
    formatStamp?: (time: Date) => string
    /** `default` is the overview's 88px plot, `lg` the graphs page's 160px. */
    size?: 'default' | 'lg'
    /** History still loading: the frame holds its height with a placeholder. */
    loading?: boolean
    /** The samples are another range's, kept until the new ones are here. */
    stale?: boolean
    /** Shown in place of the plot when there is nothing to draw. */
    message?: ReactNode
    /** Ease a new set of samples into place. Off for a scrolling window. */
    animate?: boolean
    className?: string
}

/* The plot is drawn on a fixed viewBox stretched to the box
   (preserveAspectRatio none); strokes keep their weight through
   vector-effect. */
const VIEW_W = 1000
const VIEW_H = 100

/* Far more points than pixels only makes the path heavy: a day of per-minute
   samples is 1,440. Buckets keep the highest sample so a spike survives. */
const MAX_POINTS = 360

const plotHeights = { default: 88, lg: 160 } as const

/* The time row: 8px above 12px labels, 12px below (Main board). */
const TIME_ROW = 32

interface Prepared {
    timestamps: Date[]
    series: number[][]
}

const downsample = (timestamps: Date[], series: number[][]): Prepared => {
    const count = timestamps.length
    if (count <= MAX_POINTS) return { timestamps, series }

    const size = Math.ceil(count / MAX_POINTS)
    const times: Date[] = []
    const values: number[][] = series.map(() => [])

    for (let start = 0; start < count; start += size) {
        times.push(timestamps[start])
        series.forEach((source, index) => {
            let peak = Number.NaN
            for (let i = start; i < Math.min(start + size, count); i++) {
                const value = source[i]
                if (Number.isFinite(value) && !(value <= peak)) peak = value
            }
            values[index].push(peak)
        })
    }

    return { timestamps: times, series: values }
}

/* How long a finger rests before the plot reads it as a hold. */
const HOLD_MS = 120

const clamp01 = (value: number) => Math.min(Math.max(value, 0), 1)

/**
 * The sample closest to `time`, or `null` when `time` falls more than half a
 * step outside the samples (another chart in the grid covers a longer span).
 */
const nearestIndex = (timestamps: Date[], time: number) => {
    const last = timestamps.length - 1
    const first = timestamps[0].getTime()
    const end = timestamps[last].getTime()
    const half = (end - first) / last / 2

    if (time < first - half || time > end + half) return null

    let low = 0
    let high = last
    while (low < high) {
        const mid = (low + high) >> 1
        if (timestamps[mid].getTime() < time) low = mid + 1
        else high = mid
    }

    return low > 0 &&
        time - timestamps[low - 1].getTime() < timestamps[low].getTime() - time
        ? low - 1
        : low
}

const paths = (values: number[], max: number) => {
    const last = values.length - 1
    const x = (index: number) => ((index / last) * VIEW_W).toFixed(1)
    const y = (value: number) =>
        (VIEW_H - clamp01(value / max) * VIEW_H).toFixed(2)

    let line = ''
    let area = ''
    let run: number[] = []

    const close = () => {
        if (run.length > 1) {
            const points = run.map(i => `${x(i)},${y(values[i])}`)
            line += `M${points.join('L')}`
            area += `M${x(run[0])},${VIEW_H}L${points.join('L')}L${x(run[run.length - 1])},${VIEW_H}Z`
        }
        run = []
    }

    values.forEach((value, index) => {
        if (Number.isFinite(value)) run.push(index)
        else close()
    })
    close()

    return { line, area }
}

/* Where the five time labels come from: the first and last sample and three
   evenly between, as on the Main board. */
const timeLabelIndexes = (count: number) =>
    [0, 1, 2, 3, 4].map(step => Math.round((step / 4) * (count - 1)))

/**
 * One metric as a chart cell (Main board, Usage): the label at the top left,
 * the current figure with its unit and capacity at the top right, a line with
 * a light fill in the series color over four gridlines, its own axis on the
 * right with the unit on every tick, and times along the bottom.
 *
 * The cell has no surface of its own: put cells in a `ChartGrid` inside a
 * `CardContent variant='flush'`. Hovering the plot shows the values at that
 * moment, in every chart of the grid at once; so does a finger on it. A new set of samples with the same shape eases into place over
 * 500ms (Motion board, "Meters retarget"); under reduced motion it snaps.
 */
const MetricChart = ({
    label,
    value,
    unit,
    capacity,
    color,
    timestamps,
    series,
    axis,
    formatValue,
    formatTime,
    formatStamp = formatTime,
    size = 'default',
    loading = false,
    stale = false,
    message,
    animate = true,
    className,
}: MetricChartProps) => {
    const height = plotHeights[size]
    // Inside a `ChartGrid` the hovered moment is shared with the other charts.
    const shared = useContext(ChartHoverContext)
    const own = useChartHover()
    const {
        time: hoverTime,
        touch: isTouch,
        setTime: setHoverTime,
    } = shared ?? own

    const prepared = useMemo(
        () =>
            downsample(
                timestamps,
                series.map(entry => entry.values)
            ),
        [timestamps, series]
    )

    const count = prepared.timestamps.length
    const drawable = !loading && !message && count > 1

    const shapes = useMemo(
        () =>
            drawable
                ? prepared.series.map(values => paths(values, axis.max))
                : [],
        [drawable, prepared, axis.max]
    )

    const read = (plot: HTMLElement, clientX: number, touch: boolean) => {
        const box = plot.getBoundingClientRect()
        const fraction = clamp01((clientX - box.left) / box.width)
        const index = Math.round(fraction * (count - 1))
        setHoverTime(prepared.timestamps[index].getTime(), touch)
    }

    /*
     * A finger reads the plot by a tap, a hold or a drag along it, and the
     * readout stays when it lifts. A finger that moves up or down is scrolling
     * the page (`touch-pan-y`): the browser cancels the pointer, and nothing
     * may have flashed up by then, so the first touch waits a moment.
     */
    const finger = useRef<{ x: number; y: number; timer: number } | null>(null)

    const release = () => {
        window.clearTimeout(finger.current?.timer)
        finger.current = null
    }

    const onPointerDown = (event: PointerEvent<HTMLDivElement>) => {
        if (event.pointerType !== 'touch') return

        const { currentTarget: plot, clientX: x, clientY: y } = event
        release()
        finger.current = {
            x,
            y,
            timer: window.setTimeout(() => read(plot, x, true), HOLD_MS),
        }
    }

    const onPointerMove = (event: PointerEvent<HTMLDivElement>) => {
        const { currentTarget: plot, clientX, clientY } = event

        if (event.pointerType !== 'touch') return read(plot, clientX, false)

        const start = finger.current
        if (!start) return

        const across = Math.abs(clientX - start.x)
        if (across > 4 && across > Math.abs(clientY - start.y)) {
            window.clearTimeout(start.timer)
            read(plot, clientX, true)
        }
    }

    const onPointerUp = (event: PointerEvent<HTMLDivElement>) => {
        if (event.pointerType !== 'touch' || !finger.current) return

        release()
        read(event.currentTarget, event.clientX, true)
    }

    const onPointerCancel = () => {
        release()
        setHoverTime(null)
    }

    useEffect(() => release, [])

    // Until a tap somewhere else.
    const isHeld = isTouch && hoverTime !== null
    useEffect(() => {
        if (!isHeld) return

        const dismiss = ({ target }: globalThis.PointerEvent) => {
            if (!(target as Element).closest?.('[data-chart-plot]'))
                setHoverTime(null)
        }
        document.addEventListener('pointerdown', dismiss)

        return () => document.removeEventListener('pointerdown', dismiss)
    }, [isHeld, setHoverTime])

    const hoverIndex =
        drawable && hoverTime !== null
            ? nearestIndex(prepared.timestamps, hoverTime)
            : null
    const hoverLeft = hoverIndex === null ? 0 : (hoverIndex / (count - 1)) * 100

    return (
        <div
            data-slot={'metric-chart'}
            className={cn('@container/chart min-w-0 pt-3 pl-4', className)}
        >
            <div
                // The figure goes under a label that has no room beside it.
                className={
                    'flex min-h-7 flex-wrap items-baseline justify-between gap-x-3 pr-4'
                }
            >
                <div className={'flex min-w-0 items-baseline gap-3'}>
                    <span className={'text-muted-foreground truncate'}>
                        {label}
                    </span>
                    {series.length > 1 && (
                        <span
                            className={
                                'text-meta text-faint hidden items-center gap-2.5 @[26rem]/chart:flex'
                            }
                        >
                            {series.map((entry, index) => (
                                <span
                                    key={entry.label}
                                    className={'flex items-center gap-1.5'}
                                >
                                    <SeriesSwatch
                                        color={color}
                                        secondary={index > 0}
                                    />
                                    {entry.label}
                                </span>
                            ))}
                        </span>
                    )}
                </div>
                <span
                    className={
                        'ml-auto flex shrink-0 items-baseline gap-1.5 tabular-nums'
                    }
                >
                    {value === undefined ? (
                        <Skeleton className={'h-5 w-14 self-center'} />
                    ) : (
                        <span
                            className={
                                'text-figure text-foreground whitespace-nowrap'
                            }
                        >
                            {value}
                            {unit && (
                                <span
                                    className={
                                        'text-hint ml-[3px] tracking-normal'
                                    }
                                >
                                    {unit}
                                </span>
                            )}
                        </span>
                    )}
                    {capacity && (
                        <span className={'text-hint whitespace-nowrap'}>
                            {capacity}
                        </span>
                    )}
                </span>
            </div>

            {message && !loading ? (
                <div
                    className={
                        'text-muted-foreground mt-[13px] mr-4 flex items-center justify-center text-center'
                    }
                    style={{ height: height + TIME_ROW }}
                >
                    {message}
                </div>
            ) : (
                <div
                    className={cn(
                        'mt-[13px] grid grid-cols-[minmax(0,1fr)_auto] gap-x-2.5 pr-2 transition-opacity duration-150 motion-reduce:transition-none',
                        stale && 'opacity-50'
                    )}
                >
                    <div
                        data-chart-plot={''}
                        className={
                            'relative touch-pan-y shadow-[inset_0_-1px_0_color-mix(in_srgb,var(--edge)_60%,transparent)] select-none [-webkit-touch-callout:none]'
                        }
                        style={{ height }}
                        {...(drawable && {
                            onPointerDown,
                            onPointerMove,
                            onPointerUp,
                            onPointerCancel,
                        })}
                        onPointerLeave={event => {
                            if (event.pointerType !== 'touch')
                                setHoverTime(null)
                        }}
                    >
                        {[0, 25, 50, 75].map(top => (
                            <span
                                key={top}
                                aria-hidden
                                className={
                                    'bg-hairline/70 absolute inset-x-0 h-px'
                                }
                                style={{ top: `${top}%` }}
                            />
                        ))}

                        {loading && (
                            <Skeleton
                                className={
                                    'absolute inset-x-0 bottom-0 h-1/2 rounded-none'
                                }
                            />
                        )}

                        {drawable && (
                            <svg
                                aria-hidden
                                viewBox={`0 0 ${VIEW_W} ${VIEW_H}`}
                                preserveAspectRatio={'none'}
                                className={
                                    'absolute inset-0 size-full overflow-visible'
                                }
                            >
                                <path
                                    d={shapes[0].area}
                                    style={retarget(shapes[0].area)}
                                    fill={color}
                                    fillOpacity={0.1}
                                    className={
                                        animate ? retargetClass : undefined
                                    }
                                />
                                {shapes
                                    .map((shape, index) => (
                                        <path
                                            key={index}
                                            d={shape.line}
                                            style={retarget(shape.line)}
                                            fill={'none'}
                                            stroke={color}
                                            strokeWidth={1.75}
                                            strokeLinejoin={'round'}
                                            strokeLinecap={'round'}
                                            strokeOpacity={index ? 0.55 : 1}
                                            strokeDasharray={
                                                index ? '4 3' : undefined
                                            }
                                            vectorEffect={'non-scaling-stroke'}
                                            className={
                                                animate
                                                    ? retargetClass
                                                    : undefined
                                            }
                                        />
                                    ))
                                    .reverse()}
                            </svg>
                        )}

                        {hoverIndex !== null && (
                            <Readout
                                left={hoverLeft}
                                above={isTouch}
                                color={color}
                                axisMax={axis.max}
                                stamp={formatStamp(
                                    prepared.timestamps[hoverIndex]
                                )}
                                rows={series.map((entry, index) => ({
                                    label: entry.label,
                                    value: prepared.series[index][hoverIndex],
                                }))}
                                formatValue={formatValue}
                            />
                        )}
                    </div>

                    <div
                        aria-hidden
                        className={
                            'text-faint -my-1.5 flex min-w-[54px] flex-col justify-between text-xs leading-3 whitespace-nowrap tabular-nums'
                        }
                        style={{ height: height + 12 }}
                    >
                        {axis.ticks.map((tick, index) => (
                            <span key={index}>{drawable ? tick : ''}</span>
                        ))}
                    </div>

                    <div
                        aria-hidden
                        className={
                            'text-faint flex justify-between pt-2 pb-3 text-xs leading-3 whitespace-nowrap tabular-nums'
                        }
                    >
                        {drawable ? (
                            timeLabelIndexes(count).map((index, position) => (
                                <span
                                    key={position}
                                    className={cn(
                                        (position === 1 || position === 3) &&
                                            'hidden @[26rem]/chart:inline'
                                    )}
                                >
                                    {formatTime(prepared.timestamps[index])}
                                </span>
                            ))
                        ) : (
                            <span>&nbsp;</span>
                        )}
                    </div>

                    {drawable && (
                        <ChartSummary
                            from={formatStamp(timestamps[0])}
                            to={formatStamp(timestamps[timestamps.length - 1])}
                            series={series}
                            formatValue={formatValue}
                        />
                    )}
                </div>
            )}
        </div>
    )
}

/* A new path of the same shape eases from the old one. Paths of a different
   length (another range) cannot interpolate and simply swap. */
const retargetClass =
    'transition-[d] duration-500 ease-in-out motion-reduce:transition-none'

const retarget = (d: string) => ({ d: `path("${d}")` }) as CSSProperties

const SeriesSwatch = ({
    color,
    secondary,
}: {
    color: string
    secondary: boolean
}) => (
    <svg aria-hidden width={12} height={2} className={'overflow-visible'}>
        <line
            x1={0}
            y1={1}
            x2={12}
            y2={1}
            stroke={color}
            strokeWidth={1.75}
            strokeOpacity={secondary ? 0.55 : 1}
            strokeDasharray={secondary ? '4 3' : undefined}
        />
    </svg>
)

interface ReadoutProps {
    /** Percent from the plot's left edge. */
    left: number
    /** Over the plot instead of in it, where a finger would cover it. */
    above: boolean
    color: string
    axisMax: number
    stamp: string
    rows: { label: string; value: number }[]
    formatValue: (value: number) => string
}

/**
 * The values at the hovered moment: a hairline down the plot, a dot where it
 * crosses each line, and a glass label beside it that flips to the left past
 * the middle so it never leaves the cell.
 */
const Readout = ({
    left,
    above,
    color,
    axisMax,
    stamp,
    rows,
    formatValue,
}: ReadoutProps) => (
    <div aria-hidden className={'pointer-events-none absolute inset-0'}>
        <span
            className={'bg-edge absolute inset-y-0 w-px'}
            style={{ left: `${left}%` }}
        />
        {rows.map(
            (row, index) =>
                Number.isFinite(row.value) && (
                    <span
                        key={row.label}
                        className={
                            'ring-card absolute size-[7px] -translate-1/2 rounded-full ring-2'
                        }
                        style={{
                            left: `${left}%`,
                            top: `${100 - clamp01(row.value / axisMax) * 100}%`,
                            background: color,
                            opacity: index ? 0.6 : 1,
                        }}
                    />
                )
        )}
        <div
            data-slot={'chart-readout'}
            className={cn(
                'glass shadow-glass rounded-control absolute z-10 flex flex-col gap-0.5 px-2.5 py-1.5 text-xs whitespace-nowrap tabular-nums',
                above ? 'bottom-full mb-0.5' : 'top-0',
                left > 55 ? '-translate-x-[calc(100%+8px)]' : 'translate-x-2'
            )}
            style={{ left: `${left}%` }}
        >
            <span className={'text-faint'}>{stamp}</span>
            {rows.map(row => (
                <span key={row.label} className={'flex justify-between gap-3'}>
                    {rows.length > 1 && (
                        <span className={'text-muted-foreground'}>
                            {row.label}
                        </span>
                    )}
                    <span className={'text-foreground font-medium'}>
                        {Number.isFinite(row.value)
                            ? formatValue(row.value)
                            : t`No sample`}
                    </span>
                </span>
            ))}
        </div>
    </div>
)

export default memo(MetricChart)
