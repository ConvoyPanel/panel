import ServerNotices from '@/features/servers/components/client/Status/ServerNotices.tsx'
import ISOLibraryList from '@/features/servers/media/components/ISOLibraryList.tsx'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'

import Heading from '@/components/ui/Typography/Heading.tsx'

const ServerISOLibrary = () => {
    const { serverUuid } = Route.useParams()

    return (
        <>
            <Heading>
                <Trans>ISO library</Trans>
            </Heading>
            <ServerNotices />
            <ISOLibraryList uuid={serverUuid} />
        </>
    )
}

export const Route = createLazyFileRoute(
    '/_app/servers/$serverUuid/iso-library'
)({
    component: ServerISOLibrary,
    // @ts-ignore
    meta: () => [{ title: t`ISO library` }],
})
