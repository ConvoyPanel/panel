import { imageGroupQueries } from '@/features/images/api.ts'
import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

import { prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/admin/_dashboard/images')({
    loader: () => prefetch(imageGroupQueries.list({})),
    staticData: {
        title: msg`Images`,
        permission: 'image-groups.read',
    },
})
