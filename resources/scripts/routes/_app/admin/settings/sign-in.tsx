import { oauthSettingsQuery } from '@/features/settings/api.ts'
import { createFileRoute } from '@tanstack/react-router'

import { queryClient } from '@/lib/query-client.ts'

export const Route = createFileRoute('/_app/admin/settings/sign-in')({
    loader: () => queryClient.ensureQueryData(oauthSettingsQuery()),
    staticData: {
        title: 'Single sign-on',
    },
})
