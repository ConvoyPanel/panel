import UsageGraphs from '@/features/servers/components/client/Graphs/UsageGraphs.tsx'
import { createLazyFileRoute } from '@tanstack/react-router'

export const Route = createLazyFileRoute('/_app/servers/$serverUuid/graphs')({
    component: () => <UsageGraphs uuid={Route.useParams().serverUuid} />,
    // @ts-ignore
    meta: () => [{ title: 'Graphs' }],
})
