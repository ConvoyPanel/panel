import { serverUsageQueries as adminUsageQueries } from '@/features/servers/admin/api.ts'
import { type TimeRange, serverQueries } from '@/features/servers/detail/api.ts'
import type {
    Server,
    ServerResources,
    ServerTimepointData,
} from '@/types/server'
import { formatAmount, formatNumber } from '@/utils/format.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { useLingui } from '@lingui/react/macro'
import { type UseQueryOptions, useQuery } from '@tanstack/react-query'
import byteSize from 'byte-size'
import { format } from 'date-fns'
import { createElement, useEffect, useMemo, useRef, useState } from 'react'

import { formatDay, formatDayTime, formatMonth } from '@/lib/dates.ts'

import {
    type MetricChartProps,
    byteRateAxis,
    bytesAxis,
    percentAxis,
} from '@/components/ui/Chart'

/**
 * A history range from the API, which has these five presets and no others,
 * or `live`: the last few minutes, built in the browser from the state polls.
 */
export type UsageRange = TimeRange | 'live'

/** The range control's labels. */
export const rangeLabels: Record<UsageRange, MessageDescriptor> = {
    live: msg`Live`,
    hour: msg`1h`,
    day: msg`24h`,
    week: msg`7d`,
    month: msg`30d`,
    year: msg`1y`,
}

const emptyMessages: Record<TimeRange, MessageDescriptor> = {
    hour: msg`No usage recorded in the last hour`,
    day: msg`No usage recorded in the last 24 hours`,
    week: msg`No usage recorded in the last 7 days`,
    month: msg`No usage recorded in the last 30 days`,
    year: msg`No usage recorded in the last year`,
}

type TimeFormatter = (time: Date) => string

const clock: TimeFormatter = time => format(time, 'HH:mm')
const clockWithSeconds: TimeFormatter = time => format(time, 'HH:mm:ss')

const timeFormats: Record<UsageRange, TimeFormatter> = {
    live: clockWithSeconds,
    hour: clock,
    day: clock,
    week: formatDay,
    month: formatDay,
    year: formatMonth,
}

const stampFormats: Record<UsageRange, TimeFormatter> = {
    live: clockWithSeconds,
    hour: clock,
    day: formatDayTime,
    week: formatDayTime,
    month: formatDayTime,
    year: time => format(time, 'PP'),
}

/* Built once per range so the charts see the same functions on every render
   and their memo holds. */
const formatters = Object.fromEntries(
    (Object.keys(timeFormats) as UsageRange[]).map(range => [
        range,
        {
            time: timeFormats[range],
            stamp: stampFormats[range],
        },
    ])
) as Record<
    UsageRange,
    { time: (time: Date) => string; stamp: (time: Date) => string }
>

/** A byte count as a figure and its unit, at most one decimal. */
export const byteFigure = (bytes: number) => {
    const size = byteSize(bytes, { units: 'iec', precision: 1 })

    return { value: size.value, unit: size.unit }
}

export const formatBytes = (bytes: number) => {
    const { value, unit } = byteFigure(bytes)

    return `${value} ${unit}`
}

/** "20 GiB", or "20 GiB + 100 GiB" with a second disk. */
export const diskSizes = ({ disk, diskSizes }: Server) =>
    (diskSizes.length > 0 ? diskSizes : [disk]).map(formatBytes).join(' + ')

const formatRate = (bytes: number) => `${formatBytes(bytes)}/s`

/* Always one decimal, so the figure keeps its width from one poll to the next. */
const formatPercent = (value: number) =>
    `${formatNumber(value, 1, { fixed: true })}%`

const peak = (...lists: number[][]) =>
    lists.reduce(
        (max, list) =>
            list.reduce(
                (top, value) =>
                    Number.isFinite(value) && value > top ? value : top,
                max
            ),
        0
    )

/**
 * A value that changes at most once a `interval`. Live state is polled every
 * 50ms; printed raw, the figures would rewrite themselves twenty times a
 * second. Held, they snap to the new reading once a second (Motion board:
 * digits snap, they do not count up).
 */
export const useHeldValue = <T>(value: T, interval = 1000): T => {
    const latest = useRef(value)
    latest.current = value

    const [held, setHeld] = useState(value)

    useEffect(() => {
        const timer = window.setInterval(
            () => setHeld(latest.current),
            interval
        )

        return () => window.clearInterval(timer)
    }, [interval])

    // The first reading shows at once rather than a second late.
    return held === undefined ? value : held
}

export interface LiveUsage {
    /** 0 to 1 of the server's vCPUs. */
    cpuUsed: number
    memoryUsed: number
    /** What the running guest has, or a stopped one starts with. */
    memoryTotal: number
    /** Bytes since the guest started. */
    diskRead?: number | null
    diskWrite?: number | null
    netIn?: number | null
    netOut?: number | null
}

/** How much of a disk is used when it turns red, here and on Storage. */
export const NEARLY_FULL = 0.9

/** How often the state query polls, so how far apart live samples are. */
const LIVE_STEP = 2_000

/** Five minutes of live samples. */
const LIVE_SLOTS = 150

/* Polling stops while the tab is hidden. A run with a hole this long in it
   starts over rather than drawing one rate across the hole. */
const LIVE_GAP = 10_000

interface LiveSample {
    at: number
    cpu: number
    memory: number
    read: number
    write: number
    in: number
    out: number
}

/** The change in a byte counter per second, or NaN when there is none to give. */
const counterRate = (
    now: number | null | undefined,
    before: number | null | undefined,
    seconds: number
) =>
    now == null || before == null || now < before
        ? Number.NaN
        : (now - before) / seconds

/**
 * The live readings collected since the card mounted, at most `LIVE_SLOTS`,
 * oldest first. Disk and network come as counters, so their rates come from
 * two readings in a row. A counter that went down means the guest restarted,
 * and that sample has no rate.
 */
export const useLiveSamples = (
    live: LiveUsage | undefined,
    updatedAt: number
): LiveSample[] => {
    const [samples, setSamples] = useState<LiveSample[]>([])
    const previous = useRef<{ at: number; live: LiveUsage } | null>(null)

    useEffect(() => {
        if (!live || !updatedAt || previous.current?.at === updatedAt) return

        const before = previous.current
        previous.current = { at: updatedAt, live }

        const elapsed = before ? updatedAt - before.at : 0
        const continues = before !== null && elapsed > 0 && elapsed <= LIVE_GAP
        const seconds = elapsed / 1000
        const rate = (key: 'diskRead' | 'diskWrite' | 'netIn' | 'netOut') =>
            continues
                ? counterRate(live[key], before.live[key], seconds)
                : Number.NaN

        const sample: LiveSample = {
            at: updatedAt,
            cpu: Math.min(live.cpuUsed * 100, 100),
            memory: live.memoryUsed,
            read: rate('diskRead'),
            write: rate('diskWrite'),
            in: rate('netIn'),
            out: rate('netOut'),
        }

        setSamples(list =>
            continues ? [...list, sample].slice(-LIVE_SLOTS) : [sample]
        )
    }, [live, updatedAt])

    return samples
}

interface UsageHistory {
    timestamps: Date[]
    cpu: number[]
    memory: number[]
    read: number[]
    write: number[]
    in: number[]
    out: number[]
}

const recordedHistory = (points: ServerTimepointData[]): UsageHistory => ({
    timestamps: points.map(point => point.timestamp),
    cpu: points.map(point => Math.min(point.cpuUsed * 100, 100)),
    memory: points.map(point => point.memoryUsed),
    read: points.map(point => point.disk.read),
    write: points.map(point => point.disk.write),
    in: points.map(point => point.network.in),
    out: points.map(point => point.network.out),
})

/**
 * The line through `known` at each of `times`, both oldest first. NaN before
 * the first known value and after the last.
 */
const along = (times: number[], known: { at: number; value: number }[]) => {
    let next = 0

    return times.map(time => {
        while (next < known.length && known[next].at < time) next++

        const after = known[next]
        if (after?.at === time) return after.value

        const before = known[next - 1]
        if (!before || !after) return Number.NaN

        return (
            before.value +
            ((after.value - before.value) * (time - before.at)) /
                (after.at - before.at)
        )
    })
}

/* The live window is always `LIVE_SLOTS` wide, with the samples at the right,
   so the time labels hold still. What comes before the first sample is the
   recorded hour's, which has a point a minute. */
const liveHistory = (
    samples: LiveSample[],
    recorded: UsageHistory
): UsageHistory => {
    const empty = LIVE_SLOTS - samples.length
    const start = samples.length ? samples[0].at : Date.now()
    const before = Array.from(
        { length: empty },
        (_, index) => start - (empty - index) * LIVE_STEP
    )

    const values = (key: Exclude<keyof UsageHistory, 'timestamps'>) => {
        const known = [
            ...recorded.timestamps.map((time, index) => ({
                at: time.getTime(),
                value: recorded[key][index],
            })),
            ...samples.map(sample => ({ at: sample.at, value: sample[key] })),
        ].filter(
            ({ at, value }, index) =>
                Number.isFinite(value) &&
                (at < start || index >= recorded.timestamps.length)
        )

        // A rate takes two readings, so the first sample has none of its own.
        const [first, ...rest] = samples
        const drawn = first
            ? [
                  ...along([...before, first.at], known),
                  ...rest.map(sample => sample[key]),
              ]
            : along(before, known)

        return drawn
    }

    return {
        timestamps: [
            ...before.map(time => new Date(time)),
            ...samples.map(sample => new Date(sample.at)),
        ],
        cpu: values('cpu'),
        memory: values('memory'),
        read: values('read'),
        write: values('write'),
        in: values('in'),
        out: values('out'),
    }
}

interface Options {
    uuid: string
    server: Server | undefined
    /** The latest live reading, or undefined while it loads or is unknown. */
    live: LiveUsage | undefined
    /** Asked and could not get a reading (the node is unreachable). */
    liveUnknown: boolean
    /** The live readings so far, drawn when `range` is `live`. */
    liveSamples: LiveSample[]
    range: UsageRange
    size?: MetricChartProps['size']
    /**
     * Which API to read history and disk use from: the client one on a
     * customer's screen, the admin one on the admin overview, where the
     * client endpoints refuse an administrator who may only read servers.
     */
    source?: UsageSource
}

export type UsageSource = 'client' | 'admin'

// The key's type is the only difference between the two APIs' queries, and
// it is what keeps a union of them from reaching `useQuery`.
type UsageQuery<T> = UseQueryOptions<T, Error, T, any>

interface UsageQueries {
    statistics: (
        uuid: string,
        range: TimeRange
    ) => UsageQuery<ServerTimepointData[]>
    resources: (uuid: string) => UsageQuery<ServerResources>
}

const usageQueries: Record<UsageSource, UsageQueries> = {
    client: serverQueries,
    admin: adminUsageQueries,
}

export type UsageChart = MetricChartProps & { key: string }

/**
 * The four usage charts for a server: CPU, memory, disk and network, each with
 * its current figure over the history for `range`.
 *
 * History comes from the statistics endpoint, which has CPU, memory, disk I/O
 * and network rates but no disk-used history. So the disk's headline is how
 * full it is, and its chart the read and write rates. How much of the month's
 * bandwidth is used is on a card of its own (`BandwidthCard`).
 */
export const useServerUsage = ({
    uuid,
    server,
    live,
    liveUnknown,
    liveSamples,
    range,
    size = 'default',
    source = 'client',
}: Options): UsageChart[] => {
    const { t, i18n } = useLingui()
    const queries = usageQueries[source]
    const isLive = range === 'live'
    const statistics = useQuery({
        ...queries.statistics(uuid, isLive ? 'hour' : range),
        refetchInterval: isLive ? false : 60_000,
    })
    const resources = useQuery(queries.resources(uuid))
    // Nothing comes from a node that's away, so nothing waits for it.
    const isAway = !!server?.isNodeUnreachable
    const hasNoHistory = statistics.isError || (isAway && !statistics.data)
    // How full the disk was says nothing once its VM is gone or replaced.
    const isGone = !!server?.isGuestMissing || !!server?.isGuestUnrecognized
    const usage = isGone ? undefined : resources.data
    const hasNoResources = resources.isError || ((isAway || isGone) && !usage)

    const loading = isLive
        ? liveSamples.length === 0 && !liveUnknown
        : statistics.isPending && !isAway

    const createdAt = server?.createdAt
    const isInstalled = !!server?.image

    const incoming = useMemo(() => {
        // The lines start when the server was created: before that there was
        // no VM, or another one with the same VMID. An imported server's VM
        // is older than the server, so there only the empty time goes.
        const points = (statistics.data ?? []).filter(
            point =>
                !createdAt ||
                point.timestamp >= createdAt ||
                (!isInstalled && (point.memoryUsed > 0 || point.cpuUsed > 0))
        )
        const recorded = recordedHistory(points)

        return isLive ? liveHistory(liveSamples, recorded) : recorded
    }, [isLive, liveSamples, statistics.data, createdAt, isInstalled])

    // The last range that had its graphs. They stay, dimmed and with their own
    // times, until the range that was picked has its own.
    const [drawn, setDrawn] = useState({ uuid, range, history: incoming })
    if (!loading && drawn.history !== incoming) {
        setDrawn({ uuid, range, history: incoming })
    }

    const stale =
        loading && drawn.uuid === uuid && drawn.history.timestamps.length > 1
    const history = stale ? drawn.history : incoming
    const shownRange = stale ? drawn.range : range

    const series = useMemo(
        () => ({
            cpu: [{ label: t`CPU`, values: history.cpu }],
            memory: [{ label: t`Memory`, values: history.memory }],
            disk: [
                { label: t`Read`, values: history.read },
                { label: t`Write`, values: history.write },
            ],
            network: [
                { label: t`In`, values: history.in },
                { label: t`Out`, values: history.out },
            ],
        }),
        [history, t]
    )

    // What the guest runs with, which is not the server's own setting while a
    // change to that waits for a restart.
    const memoryLimit = live?.memoryTotal || server?.memory || 0
    const axes = useMemo(
        () => ({
            cpu: percentAxis(peak(history.cpu)),
            memory:
                memoryLimit > 0
                    ? bytesAxis(memoryLimit)
                    : byteRateAxis(peak(history.memory), ''),
            disk: byteRateAxis(peak(history.read, history.write)),
            network: byteRateAxis(peak(history.in, history.out)),
        }),
        [history, memoryLimit]
    )

    const message =
        range === 'live'
            ? liveUnknown && liveSamples.length === 0
                ? t`Couldn't load live usage`
                : undefined
            : hasNoHistory
              ? t`Couldn't load usage history`
              : !loading && history.timestamps.length < 2
                ? i18n._(emptyMessages[range])
                : undefined

    const shared = {
        timestamps: history.timestamps,
        formatTime: formatters[shownRange].time,
        formatStamp: formatters[shownRange].stamp,
        loading: loading && !stale,
        stale,
        message,
        size,
        // A full live window shifts one slot a poll; easing every point to
        // its neighbor's height reads as a wobble, not a scroll.
        animate: !isLive,
    }

    const unknown = liveUnknown ? '—' : undefined

    // The host's own work for the guest counts too, so Proxmox can report a
    // little over 100% of its vCPUs.
    const cpu = live
        ? formatPercent(Math.min(live.cpuUsed * 100, 100))
        : unknown
    const memory = live ? byteFigure(live.memoryUsed) : undefined

    const diskSize = usage?.totalBytes ?? (hasNoResources ? server?.disk : null)
    const cpuTotal = server?.cpu
    const diskTotal = diskSize == null ? null : formatBytes(diskSize)
    const memoryTotal = formatBytes(memoryLimit)

    const disk = usage
        ? {
              figure: byteFigure(usage.usedBytes),
              of: t`of ${diskTotal}`,
          }
        : hasNoResources
          ? {
                // No guest agent to ask, so how full it is can't be known.
                figure: { value: '—', unit: '' },
                of: diskTotal ? t`of ${diskTotal}` : undefined,
            }
          : undefined

    const isNearlyFull =
        !!usage &&
        usage.totalBytes > 0 &&
        usage.usedBytes / usage.totalBytes >= NEARLY_FULL

    // In and out together, right now, which takes two live readings.
    const speed = liveSamples
        .map(sample => sample.in + sample.out)
        .filter(Number.isFinite)
        .at(-1)
    const isSpeedUnknown = live && (live.netIn == null || live.netOut == null)
    const [speedValue, speedUnit] =
        speed === undefined || liveUnknown
            ? [isSpeedUnknown ? '—' : unknown]
            : formatAmount(speed).split('\u00a0')

    return [
        {
            key: 'cpu',
            label: t`CPU`,
            value: cpu,
            capacity: server ? t`of ${cpuTotal} vCPU` : undefined,
            color: 'var(--chart-cpu)',
            series: series.cpu,
            axis: axes.cpu,
            formatValue: formatPercent,
            ...shared,
        },
        {
            key: 'memory',
            label: t`Memory`,
            value: memory?.value ?? unknown,
            unit: memory?.unit,
            // Proxmox counts what the guest uses to cache its disk as used.
            capacity: server ? t`of ${memoryTotal} incl. cache` : undefined,
            color: 'var(--chart-memory)',
            series: series.memory,
            axis: axes.memory,
            formatValue: formatBytes,
            ...shared,
        },
        {
            key: 'disk',
            label: t`Disk`,
            value: isNearlyFull
                ? createElement(
                      'span',
                      { className: 'text-destructive' },
                      disk?.figure.value
                  )
                : disk?.figure.value,
            unit: disk?.figure.unit,
            capacity: disk?.of,
            color: 'var(--chart-disk)',
            series: series.disk,
            axis: axes.disk,
            formatValue: formatRate,
            ...shared,
        },
        {
            key: 'network',
            label: t`Network`,
            value: speedValue,
            unit: speedUnit && `${speedUnit}/s`,
            capacity: t`now`,
            color: 'var(--chart-bandwidth)',
            series: series.network,
            axis: axes.network,
            formatValue: formatRate,
            ...shared,
        },
    ]
}
