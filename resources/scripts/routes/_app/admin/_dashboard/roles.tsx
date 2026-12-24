import { roleQueries } from '@/features/roles/api.ts'
import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

import { prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/admin/_dashboard/roles')({
    loader: () => prefetch(roleQueries.list()),
    staticData: {
        title: msg`Roles`,
        permission: 'users.read',
    },
})
