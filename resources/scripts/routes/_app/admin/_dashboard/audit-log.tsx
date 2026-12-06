import { adminAuditQueries } from '@/features/audit/api.ts'
import { createFileRoute } from '@tanstack/react-router'

import { isBareList, prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/admin/_dashboard/audit-log')({
    loader: ({ location }) => {
        if (isBareList(location)) prefetch(adminAuditQueries.list({ page: 1 }))
    },
    staticData: {
        title: 'Audit log',
    },
})
