import ConsoleView from '@/features/servers/console/ConsoleView'
import { useServer } from '@/features/servers/detail/api.ts'
import useTitle from '@/hooks/use-title.ts'
import { createLazyFileRoute } from '@tanstack/react-router'

export const Route = createLazyFileRoute(
    '/_app/(fullscreen)/servers/$serverUuid/console'
)({ component: () => <ConsolePage /> })

// The console owns its own chrome: the toolbar has to sit in the header rather
// than over the guest, and it needs the live connection to drive, so the header
// and the connection cannot live in separate components.
const ConsolePage = () => {
    const { serverUuid } = Route.useParams()
    const { type } = Route.useSearch()
    const { data: server } = useServer(serverUuid)

    useTitle(server?.name)

    return (
        // Another console is another connection, with nothing to keep.
        <ConsoleView key={type} serverUuid={serverUuid} type={type} />
    )
}
