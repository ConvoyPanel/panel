import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute('/_app/admin/_dashboard/ipam')({
    staticData: {
        title: msg`IPAM`,
        permission: 'address-block-groups.read',
    },
})
