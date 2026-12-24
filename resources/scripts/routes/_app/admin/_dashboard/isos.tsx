import { isoQueries } from '@/features/isos/api.ts'
import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

import { isBareList, prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/admin/_dashboard/isos')({
    loader: ({ location }) => {
        if (isBareList(location)) prefetch(isoQueries.list())
    },
    staticData: {
        title: msg`ISOs`,
        permission: 'isos.read',
    },
})
