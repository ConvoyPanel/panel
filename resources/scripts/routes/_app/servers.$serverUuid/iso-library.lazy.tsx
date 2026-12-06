import ISOLibraryCard from '@/features/servers/media/components/ISOLibraryCard.tsx'
import { createLazyFileRoute } from '@tanstack/react-router'

import Heading from '@/components/ui/Typography/Heading.tsx'

const ServerISOLibrary = () => {
    const { serverUuid } = Route.useParams()

    return (
        <>
            <Heading>ISO library</Heading>
            <ISOLibraryCard uuid={serverUuid} />
        </>
    )
}

export const Route = createLazyFileRoute(
    '/_app/servers/$serverUuid/iso-library'
)({
    component: ServerISOLibrary,
    // @ts-ignore
    meta: () => [{ title: 'ISO library' }],
})
