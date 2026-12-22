import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute('/_app/admin/servers/$serverId/addresses')(
    {
        staticData: {
            title: msg`IP addresses`,
        },
    }
)
