import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute('/_app/admin/_dashboard/webhooks')({
    staticData: {
        title: msg`Webhooks`,
        permission: 'settings.read',
    },
})
