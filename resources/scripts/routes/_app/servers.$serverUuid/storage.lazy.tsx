import ServerNotices from '@/features/servers/components/client/Status/ServerNotices.tsx'
import DevicesCard from '@/features/servers/storage/components/DevicesCard.tsx'
import StorageUsageCard from '@/features/servers/storage/components/StorageUsageCard.tsx'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'

import Heading from '@/components/ui/Typography/Heading.tsx'

export const Route = createLazyFileRoute('/_app/servers/$serverUuid/storage')({
    component: ServerStorage,
    // @ts-ignore
    meta: () => [{ title: t`Storage` }],
})

/** The server's disks and drives, what it boots from, and how full it is. */
function ServerStorage() {
    const { serverUuid } = Route.useParams()

    return (
        <>
            <Heading>
                <Trans>Storage</Trans>
            </Heading>
            <ServerNotices />
            <DevicesCard uuid={serverUuid} />
            <StorageUsageCard uuid={serverUuid} />
        </>
    )
}
