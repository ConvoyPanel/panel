import BandwidthCard from '@/features/bandwidth/components/BandwidthCard.tsx'
import { bandwidthAllowance } from '@/features/bandwidth/monthly-bandwidth.ts'
import { useBackupQuotaQuery } from '@/features/servers/backups/api.ts'
import RestoreFailureNotice from '@/features/servers/components/client/Backups/RestoreFailureNotice.tsx'
import AddressesCard from '@/features/servers/components/client/Overview/AddressesCard.tsx'
import PhoneAddress from '@/features/servers/components/client/Overview/PhoneAddress.tsx'
import ServerHeading from '@/features/servers/components/client/Overview/ServerHeading.tsx'
import SpecificationsCard, {
    type Specification,
} from '@/features/servers/components/client/Overview/SpecificationsCard.tsx'
import Toolbar from '@/features/servers/components/client/Overview/Toolbar.tsx'
import UsageCard from '@/features/servers/components/client/Overview/UsageCard.tsx'
import {
    diskSizes,
    formatBytes,
} from '@/features/servers/components/client/Overview/usage.ts'
import RebuildFailureNotice from '@/features/servers/components/client/Rebuild/RebuildFailureNotice.tsx'
import {
    useAddresses,
    useServer,
    useServerState,
} from '@/features/servers/detail/api.ts'
import type { Server } from '@/types/server'
import { t } from '@lingui/core/macro'
import { format } from 'date-fns'

import Skeleton from '@/components/ui/Skeleton.tsx'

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
            phoneDetails={
                server?.address
                    ? [<PhoneAddress key={'ip'} address={server.address} />]
                    : undefined
            }
        />
    )
}

const Usage = ({ server }: { server: Server | undefined }) => {
    const {
        data: state,
        dataUpdatedAt,
        isUnknown,
    } = useServerState(server?.uuid)

    if (!server?.permissions.includes('statistics.read')) return null

    return (
        <UsageCard
            uuid={server.uuid}
            server={server}
            live={state}
            liveUpdatedAt={dataUpdatedAt}
            liveUnknown={isUnknown}
        />
    )
}

/** "3 of 5", or the count alone when there is no cap. */
export const backupCount = (count: number, limit: number) =>
    limit === -1 ? String(count) : t`${count} of ${limit}`

/*
 * The allocations, then the image, backups and creation date. When this tray
 * is taller than Addresses, `CardContent`'s row cap grows each address row by
 * half its height at most and leaves the rest of that card blank.
 */
const Specifications = ({ server }: { server: Server | undefined }) => {
    const { quota, isError } = useBackupQuotaQuery()

    const rows: Specification[] | undefined = server && [
        { id: 'cpu', label: t`CPU`, value: `${server.cpu} vCPU` },
        { id: 'memory', label: t`Memory`, value: formatBytes(server.memory) },
        { id: 'disk', label: t`Disk`, value: diskSizes(server) },
        {
            id: 'bandwidth',
            label: t`Bandwidth`,
            value: bandwidthAllowance(server.bandwidth.limit),
        },
        // What is on the disk: a rebuild changes it when it replaces the VM.
        ...(server.image
            ? [{ id: 'image', label: t`Image`, value: server.image.name }]
            : []),
        // The row is there before its count, so the ones around it stay put.
        ...(server.backup.countLimit !== 0 && (quota || !isError)
            ? [
                  {
                      id: 'backups',
                      label: t`Backups`,
                      value: quota ? (
                          backupCount(quota.count, quota.countLimit)
                      ) : (
                          <Skeleton className={'h-4 w-16'} />
                      ),
                  },
              ]
            : []),
        {
            id: 'created',
            label: t`Created`,
            value: format(server.createdAt, 'PP'),
        },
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
            <RestoreFailureNotice />
            <RebuildFailureNotice server={server} />
            {/* On a phone, where the graphs are stacked, the card comes before
                them rather than four screens down. */}
            <div className={'flex flex-col gap-5 max-sm:flex-col-reverse'}>
                <Usage server={server} />
                {server && <BandwidthCard server={server} />}
            </div>
            <div
                className={
                    'grid grid-cols-[repeat(auto-fit,minmax(min(380px,100%),1fr))] gap-5'
                }
            >
                <Specifications server={server} />
                <AddressesCard server={server} addresses={addresses} />
            </div>
        </>
    )
}

export default ClientOverview
