import { createFileRoute, redirect } from '@tanstack/react-router'

// Backup policies moved into Policies, as its first tab.
export const Route = createFileRoute(
    '/_app/admin/nodes/$nodeId/backup-policies'
)({
    beforeLoad: ({ params }) => {
        throw redirect({
            to: '/admin/nodes/$nodeId/policies/backups',
            params,
            replace: true,
        })
    },
})
