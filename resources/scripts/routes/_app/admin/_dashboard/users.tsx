import { userQueries } from '@/features/users/api.ts'
import { initialTableParams } from '@/hooks/use-data-table.ts'
import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

import { isBareList, prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/admin/_dashboard/users')({
    loader: ({ location }) => {
        if (isBareList(location))
            prefetch(userQueries.list(initialTableParams()))
    },
    staticData: { title: msg`Users`, permission: 'users.read' },
})
