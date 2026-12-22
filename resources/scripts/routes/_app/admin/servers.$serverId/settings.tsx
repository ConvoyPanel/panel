import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute('/_app/admin/servers/$serverId/settings')({
    staticData: {
        title: msg`Build & limits`,
    },
})
