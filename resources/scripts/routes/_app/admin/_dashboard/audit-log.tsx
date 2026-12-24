import { adminAuditQueries } from '@/features/audit/api.ts'
import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

import { isBareList, prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/admin/_dashboard/audit-log')({
    loader: ({ location }) => {
        if (isBareList(location)) prefetch(adminAuditQueries.list({ page: 1 }))
    },
    staticData: {
        title: msg`Audit log`,
        permission: 'audit-logs.read',
    },
})
