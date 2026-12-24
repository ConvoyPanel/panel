import { currentUserQueries } from '@/features/auth/api.ts'
import { isForbiddenError, isUnauthenticatedError } from '@/utils/http.ts'
import { createFileRoute, redirect } from '@tanstack/react-router'
import { z } from 'zod'

import { queryClient } from '@/lib/query-client.ts'

const searchSchema = z.object({
    query: z.string().optional(),
    page: z.number().optional(),
    perPage: z.number().optional(),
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

        // Only a refusal means signing in is what's missing: nobody is signed
        // in, or this account can't use the panel. A request that got lost is
        // tried again, and then the error page says so at this address.
        const user = await queryClient
            .fetchQuery({
                ...currentUserQueries.detail(),
                retryDelay: attempt => 500 * 2 ** attempt,
            })
            .catch(error => {
                if (isUnauthenticatedError(error) || isForbiddenError(error)) {
                    return null
                }

                throw error
            })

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
