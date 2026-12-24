import { cacheUser, currentUserQueries } from '@/features/auth/api.ts'
import { AuthenticatedUser } from '@/types/user.ts'
import { createFileRoute, redirect } from '@tanstack/react-router'
import { z } from 'zod'

import { queryClient } from '@/lib/query-client.ts'

// Every page of the app is under this route, so a value it doesn't accept is
// dropped: an error here would replace the whole panel.
const searchSchema = z.object({
    query: z.string().optional().catch(undefined),
    page: z.coerce.number().int().positive().optional().catch(undefined),
    perPage: z.coerce.number().int().positive().optional().catch(undefined),
})

export const Route = createFileRoute('/_app')({
    validateSearch: searchSchema,
    beforeLoad: async ({ location }) => {
        // Only the first load waits for the user. After that a navigation
        // refreshes it in the background, at most once per staleTime, instead
        // of holding every click until /api/client/user answers.
        if (queryClient.getQueryData(currentUserQueries.all())) {
            void queryClient.prefetchQuery(currentUserQueries.detail())

            return
        }

        await cacheUser().catch(_ => {})

        const user = queryClient.getQueryData<AuthenticatedUser>(
            currentUserQueries.all()
        )

        if (!user) {
            throw redirect({
                to: '/auth/login',
                search: {
                    redirect: location.href !== '/' ? location.href : undefined,
                },
            })
        }
    },
})
