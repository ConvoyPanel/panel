import { createFileRoute, redirect } from '@tanstack/react-router'

// A node's Policies page opens on the first tab.
export const Route = createFileRoute('/_app/admin/nodes/$nodeId/policies/')({
    beforeLoad: ({ params }) => {
        throw redirect({
            to: '/admin/nodes/$nodeId/policies/backups',
            params,
            replace: true,
        })
    },
})
