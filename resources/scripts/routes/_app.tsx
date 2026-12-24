import { currentUserQueries } from '@/features/auth/api.ts'
import SessionEnded from '@/features/auth/components/SessionEnded.tsx'
import StaffSessionBar from '@/features/auth/components/StaffSessionBar.tsx'
import { isForbiddenError, isUnauthenticatedError } from '@/utils/http.ts'
import { Outlet, createFileRoute, redirect } from '@tanstack/react-router'
import { z } from 'zod'

import { queryClient } from '@/lib/query-client.ts'

// Every page of the app is under this route, so a value it doesn't accept is
// dropped: an error here would replace the whole panel.
const searchSchema = z.object({
    query: z.string().optional().catch(undefined),
    page: z.coerce.number().int().positive().optional().catch(undefined),
    perPage: z.coerce.number().int().positive().optional().catch(undefined),
})

const AppLayout = () => (
    <>
        <StaffSessionBar />
        <Outlet />
        <SessionEnded />
    </>
)

export const Route = createFileRoute('/_app')({
    component: AppLayout,
    validateSearch: searchSchema,
    beforeLoad: async ({ location }) => {
        // Only the first load waits for the user. After that a navigation
        // refreshes it in the background, at most once per staleTime, instead
        // of holding every click until /api/client/v1/user answers.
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
