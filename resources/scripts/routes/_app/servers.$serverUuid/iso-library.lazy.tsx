import ISOLibraryList from '@/features/servers/media/components/ISOLibraryList.tsx'
import { t } from '@lingui/core/macro'
import { createLazyFileRoute } from '@tanstack/react-router'

const ServerISOLibrary = () => {
    const { serverUuid } = Route.useParams()

    return <ISOLibraryList uuid={serverUuid} />
}

export const Route = createLazyFileRoute(
    '/_app/servers/$serverUuid/iso-library'
)({
    component: ServerISOLibrary,
    // @ts-ignore
    meta: () => [{ title: t`ISO library` }],
})
