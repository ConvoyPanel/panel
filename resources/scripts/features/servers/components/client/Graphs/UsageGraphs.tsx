import UsageCard from '@/features/servers/components/client/Overview/UsageCard.tsx'
import {
    type TimeRange,
    useServer,
    useServerState,
} from '@/features/servers/detail/api.ts'

import { Heading } from '@/components/ui/Typography'

const RANGES: TimeRange[] = ['hour', 'day', 'week', 'month', 'year']

/**
 * The graphs page: the overview's Usage tray with the charts at full width
 * and taller, over every range the API keeps.
 */
const UsageGraphs = ({ uuid }: { uuid: string }) => {
    const { data: server } = useServer(uuid)
    const { data: state, isUnknown } = useServerState(uuid)

    return (
        <>
            <Heading>Graphs</Heading>
            <UsageCard
                uuid={uuid}
                server={server}
                live={
                    state && {
                        cpuUsed: state.cpuUsed,
                        memoryUsed: state.memoryUsed,
                    }
                }
                liveUnknown={isUnknown}
                ranges={RANGES}
                size={'lg'}
                columns={1}
            />
        </>
    )
}

export default UsageGraphs
