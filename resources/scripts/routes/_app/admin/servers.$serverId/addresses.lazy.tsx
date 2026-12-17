import ServerAddressesPanel from '@/features/servers/addresses/components/ServerAddressesPanel.tsx'
import { createLazyFileRoute } from '@tanstack/react-router'

export const Route = createLazyFileRoute(
    '/_app/admin/servers/$serverId/addresses'
)({
    component: ServerAddressesIndex,
})

function ServerAddressesIndex() {
    const { serverId } = Route.useParams()

    return <ServerAddressesPanel serverId={Number(serverId)} />
}
