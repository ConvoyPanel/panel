import { provisionerQueries } from '@/features/provisioners/api.ts'
import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

import { prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/admin/_dashboard/provisioners')({
    loader: () => prefetch(provisionerQueries.list()),
    staticData: {
        title: msg`Provisioners`,
        permission: 'image-groups.read',
    },
})
