import { preloadServer } from '@/features/servers/detail/api.ts'
import { processAxiosError } from '@/utils/http.ts'
import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'
import { z } from 'zod'

export const Route = createFileRoute(
    '/_app/(fullscreen)/servers/$serverUuid/console'
)({
    validateSearch: z.object({
        type: z.enum(['novnc', 'xtermjs']).catch('novnc'),
    }),
    loader: ({ params: { serverUuid } }) =>
        preloadServer(serverUuid).catch(processAxiosError),
    staticData: { title: msg`Console` },
})
