import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute('/_app/admin/_dashboard/policies/backups')(
    {
        staticData: {
            title: msg`Backups`,
        },
    }
)
