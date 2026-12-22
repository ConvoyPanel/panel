import { createFileRoute, redirect } from '@tanstack/react-router'

// /admin/policies has no page of its own: it opens on the first tab.
export const Route = createFileRoute('/_app/admin/_dashboard/policies/')({
    beforeLoad: () => {
        throw redirect({ to: '/admin/policies/backups', replace: true })
    },
})
