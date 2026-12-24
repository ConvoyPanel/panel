import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute('/_app/admin/_dashboard/nodes/create')({
    staticData: {
        title: msg`Add node`,
        // It starts with an enrollment key.
        permission: 'anchors.manage',
    },
})
