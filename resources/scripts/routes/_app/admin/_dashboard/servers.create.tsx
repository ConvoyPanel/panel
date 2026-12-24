import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'
import { z } from 'zod'

export const Route = createFileRoute('/_app/admin/_dashboard/servers/create')({
    staticData: {
        title: msg`New server`,
        permission: 'servers.manage',
    },
    // In the address, so the browser's Back goes to the previous step. The
    // form isn't, so a step that hasn't been reached falls back to the first.
    validateSearch: z.object({
        step: z
            .enum(['owner', 'size', 'network', 'os', 'review'])
            .optional()
            .catch(undefined),
    }),
})
