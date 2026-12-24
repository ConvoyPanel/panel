import { tokenQueries } from '@/features/tokens/api.ts'
import { initialTableParams } from '@/hooks/use-data-table.ts'
import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

import { isBareList, prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/admin/_dashboard/tokens')({
    loader: ({ location }) => {
        if (isBareList(location))
            prefetch(tokenQueries.list(initialTableParams()))
    },
    staticData: {
        title: msg`API tokens`,
        permission: 'tokens.manage',
    },
})
