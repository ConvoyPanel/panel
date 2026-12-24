import UsageCard from '@/features/servers/components/client/Overview/UsageCard.tsx'
import ServerNotices from '@/features/servers/components/client/Status/ServerNotices.tsx'
import {
    type TimeRange,
    useServer,
    useServerState,
} from '@/features/servers/detail/api.ts'
import { Trans } from '@lingui/react/macro'

import { Heading } from '@/components/ui/Typography'

const RANGES: TimeRange[] = ['hour', 'day', 'week', 'month', 'year']

/**
 * The graphs page: the overview's Usage tray with the charts at full width
 * and taller, over every range the API keeps.
 */
const UsageGraphs = ({ uuid }: { uuid: string }) => {
    const { data: server } = useServer(uuid)
    const { data: state, dataUpdatedAt, isUnknown } = useServerState(uuid)

    return (
        <>
            <Heading>
                <Trans>Graphs</Trans>
            </Heading>
            <ServerNotices />
            <UsageCard
                uuid={uuid}
                server={server}
                live={state}
                liveUpdatedAt={dataUpdatedAt}
                liveUnknown={isUnknown}
                ranges={RANGES}
                size={'lg'}
                columns={1}
            />
        </>
    )
}

export default UsageGraphs
