import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute('/_app/admin/_dashboard/servers/import')({
    staticData: {
        title: 'Import server',
    },
})
