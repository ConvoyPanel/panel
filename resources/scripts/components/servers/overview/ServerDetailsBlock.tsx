import { ServerContext } from '@/state/server'
import { useChartTickLabel } from '@/util/chart'
import { Sizes, convertTimeToSmallest, formatBytes } from '@/util/helpers'
import useNotify from '@/util/useNotify'
import styled from '@emotion/styled'
import { Badge, RingProgress, Skeleton } from '@mantine/core'
import { useEffect, useMemo } from 'react'
import { Line } from 'react-chartjs-2'
import { useTranslation } from 'react-i18next'
import tw from 'twin.macro'

import { handlePollError } from '@/api/server/handlePollError'

import Card from '@/components/elements/Card'

export const StatRow = styled.div`
    ${tw`grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 border border-[#eaeaea] dark:border-[#333333] shadow-light dark:shadow-none rounded bg-white dark:bg-black`}
    & > div {
        ${tw`border-[#eaeaea] dark:border-[#333333] p-6`}
    }

    & > div > p {
        ${tw`font-semibold text-sm text-black dark:text-stone-400`}
    }

    & > div:not(:last-child) {
        ${tw`md:border-r border-[#eaeaea] dark:border-[#333333]`}
    }

    & > div:nth-of-type(-n + 2) {
        ${tw`border-b lg:border-b-0`}
    }

    & > div:nth-of-type(2) {
        ${tw`md:border-r-0 lg:border-r`}
    }

    & > div:nth-of-type(3) {
        ${tw`border-b md:border-b-0`}
    }

    & > div > p:nth-of-type(2) {
        ${tw`text-2xl font-semibold mt-1 text-foreground`}
    }
`

const ServerDetailsBlock = () => {
    const { t } = useTranslation('server.overview')
    const { t: tStrings } = useTranslation('strings')
    const uuid = ServerContext.useStoreState(state => state.server.data!.uuid)
    const server = ServerContext.useStoreState(state => state.server.data!)
    const status = ServerContext.useStoreState(state => state.status.data)
    const getStatus = ServerContext.useStoreActions(
        actions => actions.status.getStatus
    )
    const getServer = ServerContext.useStoreActions(
        actions => actions.server.getServer
    )
    const markMissing = ServerContext.useStoreActions(
        actions => actions.server.markMissing
    )
    const notify = useNotify()

    useEffect(() => {
        let active = true

        const update = async () => {
            if (!active) return

            try {
                await getStatus(uuid)
            } catch (error: any) {
                if (handlePollError(error, markMissing)) return

                // The server went into a status this page can't show, such as
                // being deleted. Reloading it lets ServerRouter put up that
                // status's screen, which takes this page down with it. If the
                // reload finds nothing blocking (the status cleared in
                // between), keep polling.
                if (error?.response?.status === 409) {
                    try {
                        await getServer(uuid)
                    } catch (e: any) {
                        if (handlePollError(e, markMissing)) return
                    }

                    setTimeout(update, 5000)

                    return
                }

                notify({
                    title: tStrings('error'),
                    message: t('poll_status_error'),
                    color: 'red',
                })

                setTimeout(update, 5000)

                return
            }

            setTimeout(update, 1000)
        }

        update()

        return () => {
            active = false
        }
    }, [])

    const memory = {
        used: formatBytes(status?.memoryUsed || 0),
        total: formatBytes(server.limits.memory),
    }

    const uptime = convertTimeToSmallest(status?.uptime || 0)

    const bandwidth = useMemo(() => {
        const limit = server.limits.bandwidth
        const usage = server.usages.bandwidth

        const total = limit !== null ? formatBytes(limit) : undefined
        // 0 is a quota of nothing: the server is throttled from the start.
        const percentage =
            limit === null
                ? 0
                : limit === 0
                ? 100
                : Math.floor((usage / limit) * 10000) / 100
        const used = formatBytes(
            usage,
            undefined,
            limit ? total!.unit : undefined
        )
        // Usage is shown in the limit's unit, which then only needs saying once.
        const usedUnit = limit || used.unit === total?.unit ? '' : used.unit

        return { used, usedUnit, total, percentage }
    }, [server])

    const cpuGraph = useChartTickLabel('CPU', 100, '%', 2)
    const memoryGraph = useChartTickLabel(
        'Memory',
        memory.total.size,
        memory.total.unit,
        2
    )

    useEffect(() => {
        if (status) {
            cpuGraph.push(Math.floor(status.cpuUsed * 10000) / 100)
            memoryGraph.push(
                formatBytes(status.memoryUsed, 2, memory.total.unit as Sizes)
                    .size
            )
        }
    }, [status])

    return (
        <>
            {!status ? (
                <Skeleton className='w-full col-span-10 !h-[421px] md:!h-[211px] lg:!h-[106px]' />
            ) : (
                <StatRow className='col-span-10'>
                    <div>
                        <p>{t('state')}</p>
                        <div className='flex space-x-2 items-center mt-1'>
                            <div className='grid place-items-center h-full'>
                                <div
                                    className={`w-3 h-3 rounded-full transition-colors ${
                                        status.state === 'running'
                                            ? 'bg-green-500'
                                            : 'bg-red-500'
                                    }`}
                                ></div>
                            </div>
                            <p className='text-2xl font-semibold text-foreground'>
                                {t(`states.${status.state}`)}
                            </p>
                        </div>
                    </div>
                    <div>
                        <p>{tStrings('cpu')}</p>
                        <p>{Math.floor(status.cpuUsed * 100)}%</p>
                    </div>
                    <div>
                        <p>{tStrings('memory')}</p>
                        <div className='flex space-x-2 items-end mt-1'>
                            <p className='text-2xl font-semibold text-foreground'>
                                {memory.used.size} {memory.used.unit}
                            </p>
                            <p className='text-sm font-semibold description mb-[0.3rem]'>
                                / {memory.total.size} {memory.total.unit}
                            </p>
                        </div>
                    </div>
                    <div>
                        <p>{t('uptime')}</p>
                        <div className='flex space-x-2 items-end mt-1'>
                            <p className='text-2xl font-semibold text-foreground'>
                                {Math.floor(uptime.time)}
                            </p>
                            <p className='text-sm font-semibold description mb-[0.3rem]'>
                                {uptime.unit}
                            </p>
                        </div>
                    </div>
                </StatRow>
            )}

            <Card className='flex flex-col justify-between items-center col-span-10 lg:col-span-2'>
                <h5 className='h5'>{tStrings('bandwidth_usage')}</h5>
                <div className='relative grid place-items-center mt-5'>
                    <h4 className='absolute text-3xl font-semibold text-foreground'>
                        {Math.floor(bandwidth.percentage)}
                    </h4>
                    <RingProgress
                        size={128}
                        thickness={12}
                        roundCaps
                        sections={[
                            {
                                value: bandwidth.percentage,
                                color:
                                    bandwidth.percentage < 100
                                        ? 'green'
                                        : 'yellow',
                            },
                        ]}
                    />
                </div>
                <Badge
                    className='!normal-case'
                    size='lg'
                    color='gray'
                    variant='outline'
                >
                    {bandwidth.used.size} {bandwidth.usedUnit} /{' '}
                    {bandwidth.total
                        ? `${bandwidth.total.size} ${bandwidth.total.unit}`
                        : tStrings('unlimited')}
                </Badge>
            </Card>

            <Card className='flex flex-col space-y-5 col-span-10 md:col-span-5 lg:col-span-4'>
                <h5 className='h5'>{tStrings('cpu')}</h5>
                <Line {...cpuGraph.props} />
            </Card>
            <Card className='flex flex-col space-y-5 col-span-10 md:col-span-5 lg:col-span-4'>
                <h5 className='h5'>{tStrings('memory')}</h5>
                <Line {...memoryGraph.props} />
            </Card>
        </>
    )
}

export default ServerDetailsBlock
