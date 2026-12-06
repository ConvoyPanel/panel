import ClientOverview from '@/features/servers/components/client/Overview/ClientOverview.tsx'
import { createLazyFileRoute } from '@tanstack/react-router'

export const Route = createLazyFileRoute('/_app/servers/$serverUuid/')({
    component: ClientOverview,
})
