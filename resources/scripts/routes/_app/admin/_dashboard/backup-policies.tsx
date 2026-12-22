import { createFileRoute, redirect } from '@tanstack/react-router'

// Backup policies moved into Policies, as its first tab.
export const Route = createFileRoute('/_app/admin/_dashboard/backup-policies')({
    beforeLoad: () => {
        throw redirect({ to: '/admin/policies/backups', replace: true })
    },
})
