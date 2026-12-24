import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute('/_app/admin/_dashboard/nodes')({
    staticData: {
        title: msg`Nodes`,
        permission: 'nodes.read',
    },
})
