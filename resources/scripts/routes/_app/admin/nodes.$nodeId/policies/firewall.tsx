import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute(
    '/_app/admin/nodes/$nodeId/policies/firewall'
)({
    staticData: {
        title: 'Firewall',
    },
})
