import { serverUsageQueries as adminUsageQueries } from '@/features/servers/admin/api.ts'
import { type TimeRange, serverQueries } from '@/features/servers/detail/api.ts'
import type {
    Server,
    ServerResources,
    ServerTimepointData,
} from '@/types/server'
import { type UseQueryOptions, useQuery } from '@tanstack/react-query'
import byteSize from 'byte-size'
import { format } from 'date-fns'
import { useEffect, useMemo, useRef, useState } from 'react'

import {
    type MetricChartProps,
    byteRateAxis,
    bytesAxis,
    percentAxis,
} from '@/components/ui/Chart'

/** The range control's labels. The API has these five presets and no others. */
export const rangeLabels: Record<TimeRange, string> = {
    hour: '1h',
    day: '24h',
    week: '7d',
    month: '30d',
    year: '1y',
}

const rangeSpans: Record<TimeRange, string> = {
    hour: 'the last hour',
    day: 'the last 24 hours',
    week: 'the last 7 days',
    month: 'the last 30 days',
    year: 'the last year',
}

const timeFormats: Record<TimeRange, string> = {
    hour: 'HH:mm',
    day: 'HH:mm',
    week: 'MMM d',
    month: 'MMM d',
    year: 'MMM yyyy',
}

const stampFormats: Record<TimeRange, string> = {
    hour: 'HH:mm',
    day: 'MMM d, HH:mm',
    week: 'MMM d, HH:mm',
    month: 'MMM d, HH:mm',
    year: 'MMM d, yyyy',
}

/* Built once per range so the charts see the same functions on every render
   and their memo holds. */
const formatters = Object.fromEntries(
    (Object.keys(timeFormats) as TimeRange[]).map(range => [
        range,
        {
            time: (time: Date) => format(time, timeFormats[range]),
            stamp: (time: Date) => format(time, stampFormats[range]),
        },
    ])
) as Record<
    TimeRange,
    { time: (time: Date) => string; stamp: (time: Date) => string }
>

/** A byte count as a figure and its unit, one decimal, no trailing `.0`. */
export const byteFigure = (bytes: number) => {
    const size = byteSize(bytes, { units: 'iec', precision: 1 })

    return { value: size.value.replace(/\.0$/, ''), unit: size.unit }
}

export const formatBytes = (bytes: number) => {
    const { value, unit } = byteFigure(bytes)

    return `${value} ${unit}`
}

const formatRate = (bytes: number) => `${formatBytes(bytes)}/s`

const formatPercent = (value: number) =>
    `${value < 10 ? value.toFixed(1).replace(/\.0$/, '') : Math.round(value)}%`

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
}

interface Options {
    uuid: string
    server: Server | undefined
    /** The latest live reading, or undefined while it loads. */
    live: LiveUsage | undefined
    /** Asked and could not get a reading (the node is unreachable). */
    liveUnknown: boolean
    range: TimeRange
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
 * The four usage charts for a server: CPU, memory, disk and bandwidth, each
 * with its current figure and capacity over the history for `range`.
 *
 * History comes from the statistics endpoint, which has CPU, memory, disk I/O
 * and network rates but no disk-used or bandwidth-used history. So the disk
 * and bandwidth headlines are how full the disk is and how much of the
 * allowance is used, and their charts are the read/write and in/out rates.
 */
export const useServerUsage = ({
    uuid,
    server,
    live,
    liveUnknown,
    range,
    size = 'default',
    source = 'client',
}: Options): UsageChart[] => {
    const queries = usageQueries[source]
    const statistics = useQuery({
        ...queries.statistics(uuid, range),
        refetchInterval: 60_000,
    })
    const resources = useQuery(queries.resources(uuid))

    const history = useMemo(() => {
        const points = statistics.data ?? []

        return {
            timestamps: points.map(point => point.timestamp),
            cpu: points.map(point => point.cpuUsed * 100),
            memory: points.map(point => point.memoryUsed),
            read: points.map(point => point.disk.read),
            write: points.map(point => point.disk.write),
            in: points.map(point => point.network.in),
            out: points.map(point => point.network.out),
        }
    }, [statistics.data])

    const series = useMemo(
        () => ({
            cpu: [{ label: 'CPU', values: history.cpu }],
            memory: [{ label: 'Memory', values: history.memory }],
            disk: [
                { label: 'Read', values: history.read },
                { label: 'Write', values: history.write },
            ],
            network: [
                { label: 'In', values: history.in },
                { label: 'Out', values: history.out },
            ],
        }),
        [history]
    )

    const memoryLimit = server?.memory ?? 0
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

    const loading = statistics.isPending
    const message = statistics.isError
        ? "Couldn't load usage history"
        : !loading && history.timestamps.length < 2
          ? `No usage recorded in ${rangeSpans[range]}`
          : undefined

    const shared = {
        timestamps: history.timestamps,
        formatTime: formatters[range].time,
        formatStamp: formatters[range].stamp,
        loading,
        message,
        size,
    }

    const unknown = liveUnknown ? '—' : undefined

    const cpu = live ? formatPercent(live.cpuUsed * 100) : unknown
    const memory = live ? byteFigure(live.memoryUsed) : undefined

    const disk = resources.data
        ? {
              figure: byteFigure(resources.data.usedBytes),
              of: `of ${formatBytes(resources.data.totalBytes)}`,
          }
        : resources.isError
          ? {
                // No guest agent to ask, so how full it is can't be known.
                figure: { value: '—', unit: '' },
                of: server ? `of ${formatBytes(server.disk)}` : undefined,
            }
          : undefined

    const bandwidth = server ? byteFigure(server.bandwidth.usage) : undefined

    return [
        {
            key: 'cpu',
            label: 'CPU',
            value: cpu,
            capacity: server ? `of ${server.cpu} vCPU` : undefined,
            color: 'var(--chart-cpu)',
            series: series.cpu,
            axis: axes.cpu,
            formatValue: formatPercent,
            ...shared,
        },
        {
            key: 'memory',
            label: 'Memory',
            value: memory?.value ?? unknown,
            unit: memory?.unit,
            capacity: server ? `of ${formatBytes(server.memory)}` : undefined,
            color: 'var(--chart-memory)',
            series: series.memory,
            axis: axes.memory,
            formatValue: formatBytes,
            ...shared,
        },
        {
            key: 'disk',
            label: 'Disk',
            value: disk?.figure.value,
            unit: disk?.figure.unit,
            capacity: disk?.of,
            color: 'var(--chart-disk)',
            series: series.disk,
            axis: axes.disk,
            formatValue: formatRate,
            ...shared,
        },
        {
            key: 'bandwidth',
            label: 'Bandwidth',
            value: bandwidth?.value,
            unit: bandwidth?.unit,
            capacity: server
                ? server.bandwidth.limit === -1
                    ? 'Unmetered'
                    : `of ${formatBytes(server.bandwidth.limit)}`
                : undefined,
            color: 'var(--chart-bandwidth)',
            series: series.network,
            axis: axes.network,
            formatValue: formatRate,
            ...shared,
        },
    ]
}
