import { addressBlockGroupQueries } from '@/features/ipam/api.ts'
import { initialTableParams } from '@/hooks/use-data-table.ts'
import { createFileRoute } from '@tanstack/react-router'

import { isBareList, prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/admin/_dashboard/ipam/')({
    loader: ({ location }) => {
        if (isBareList(location)) {
            prefetch(addressBlockGroupQueries.list(initialTableParams()))
        }
    },
})
