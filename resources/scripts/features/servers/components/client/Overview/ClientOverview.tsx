import { useBackupQuota } from '@/features/servers/backups/api.ts'
import AddressesCard from '@/features/servers/components/client/Overview/AddressesCard.tsx'
import ServerHeading from '@/features/servers/components/client/Overview/ServerHeading.tsx'
import SpecificationsCard, {
    type Specification,
} from '@/features/servers/components/client/Overview/SpecificationsCard.tsx'
import Toolbar from '@/features/servers/components/client/Overview/Toolbar.tsx'
import UsageCard from '@/features/servers/components/client/Overview/UsageCard.tsx'
import {
    useAddresses,
    useServer,
    useServerDeployment,
    useServerState,
} from '@/features/servers/detail/api.ts'
import type { Server } from '@/types/server'

/**
 * The live state is polled every 50ms, so it is read in the parts that show
 * it rather than at the top of the page: only those re-render on a poll.
 */
const Heading = () => {
    const { data: server } = useServer()
    const { data: state, isUnknown } = useServerState()

    return (
        <ServerHeading
            name={server?.name}
            hostname={server?.hostname}
            state={state}
            unknown={isUnknown}
        />
    )
}

const Usage = ({ server }: { server: Server | undefined }) => {
    const { data: state, isUnknown } = useServerState(server?.uuid)

    if (!server) return null

    return (
        <UsageCard
            uuid={server.uuid}
            server={server}
            live={
                state && {
                    cpuUsed: state.cpuUsed,
                    memoryUsed: state.memoryUsed,
                }
            }
            liveUnknown={isUnknown}
        />
    )
}

/** "3 of 5", or the count alone when there is no cap. */
export const backupCount = (count: number, limit: number) =>
    limit === -1 ? String(count) : `${count} of ${limit}`

/*
 * The allocations (vCPU, memory, disk, bandwidth) are not repeated here: they
 * are the capacities in the Usage headlines ("of 1 vCPU", "of 1 GiB"), and as
 * rows they made this tray five rows tall beside two addresses, which
 * stretched every address row to more than twice its height.
 */
const Specifications = ({ server }: { server: Server | undefined }) => {
    // Only while a deployment is on record; a finished install has none.
    const { data: deployment } = useServerDeployment(server?.uuid)
    const quota = useBackupQuota()

    const rows: Specification[] | undefined = server && [
        ...(deployment?.image?.name
            ? [{ label: 'Template', value: deployment.image.name }]
            : []),
        ...(quota && !quota.isUnavailable
            ? [
                  {
                      label: 'Backups',
                      value: backupCount(quota.count, quota.countLimit),
                  },
              ]
            : []),
    ]

    return <SpecificationsCard rows={rows} />
}

/**
 * The server overview (Main board): name and live state, actions, every usage
 * chart at once, then the specifications and addresses side by side.
 */
const ClientOverview = () => {
    const { data: server } = useServer()
    const { data: addresses } = useAddresses()

    return (
        <>
            <Heading />
            <Toolbar />
            <Usage server={server} />
            <div
                className={
                    'grid grid-cols-[repeat(auto-fit,minmax(min(380px,100%),1fr))] gap-5'
                }
            >
                <Specifications server={server} />
                <AddressesCard addresses={addresses} />
            </div>
        </>
    )
}

export default ClientOverview
