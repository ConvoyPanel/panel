import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute('/_app/admin/_dashboard/backup-policies')({
    staticData: {
        title: 'Backup policies',
    },
})
