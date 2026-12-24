import { overviewQueries } from '@/features/overview/api'
import { useUpdateNotices } from '@/features/updates/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'

import { CollectionErrorState } from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { Heading } from '@/components/ui/Typography'

import FleetCapacityCard from './FleetCapacityCard'
import LifecycleCard from './LifecycleCard'
import MetricTiles from './MetricTiles'
import NeedsAttentionCard from './NeedsAttentionCard'
import NodesCard from './NodesCard'
import SetupCard from './SetupCard'

type OverviewData = App.Data.Admin.Overview.OverviewData

/*
 * Side by side from @4xl (the column at a 1440px window is about 1190px). The
 * wider card takes 1.45 parts, as on the board, and the trays in a row share
 * one height: the shorter one's rows split the difference.
 */
const pair = 'grid grid-cols-1 gap-5 @4xl:items-stretch'
const attentionPair = `${pair} @4xl:grid-cols-[minmax(0,1.45fr)_minmax(0,1fr)]`
const nodesPair = `${pair} @4xl:grid-cols-[minmax(0,1fr)_minmax(0,1.45fr)]`

const Dashboard = ({ data }: { data: OverviewData }) => (
    <>
        <MetricTiles data={data} />

        {/* The setup steps take its place, so a problem gets a row of its own. */}
        {data.setup && <NeedsAttentionCard data={data} hideWhenClear />}

        <div className={attentionPair}>
            {data.setup ? (
                <SetupCard setup={data.setup} />
            ) : (
                <NeedsAttentionCard data={data} />
            )}
            <FleetCapacityCard data={data} />
        </div>

        <div className={nodesPair}>
            <LifecycleCard servers={data.servers} />
            <NodesCard nodes={data.nodes} />
        </div>
    </>
)

const OverviewContainer = () => {
    const { t } = useLingui()
    const { data, isPending, isError, refetch } = useQuery(
        overviewQueries.metrics()
    )
    // Both at once, or updates push their rows in after the page has settled.
    // Only for the first try, so a refused one doesn't hold the figures back.
    const notices = useUpdateNotices()
    const isFirstTry =
        notices.isPending &&
        notices.failureCount === 0 &&
        notices.errorUpdateCount === 0

    return (
        <>
            <Heading>
                <Trans>Dashboard</Trans>
            </Heading>
            {isPending || (isFirstTry && !isError) ? (
                <>
                    <Skeleton className={'rounded-tray h-[90px]'} />
                    <div className={attentionPair}>
                        <Skeleton className={'rounded-tray h-52'} />
                        <Skeleton className={'rounded-tray h-52'} />
                    </div>
                    <div className={nodesPair}>
                        <Skeleton className={'rounded-tray h-[364px]'} />
                        <Skeleton className={'rounded-tray h-[364px]'} />
                    </div>
                </>
            ) : isError ? (
                <CollectionErrorState
                    title={t`Couldn't load the dashboard`}
                    onRetry={() => void refetch()}
                />
            ) : (
                <Dashboard data={data} />
            )}
        </>
    )
}

export default OverviewContainer
