import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'
import { z } from 'zod'

export const Route = createFileRoute('/_app/admin/_dashboard/servers/import')({
    staticData: {
        title: msg`Import server`,
        permission: 'servers.manage',
    },
    // `node:vmid` of the VM to start with, from Compare servers.
    validateSearch: z.object({
        guest: z.string().optional().catch(undefined),
    }),
})
