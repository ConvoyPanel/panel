import { cacheUser, currentUserQueries } from '@/features/auth/api.ts'
import SessionEnded from '@/features/auth/components/SessionEnded.tsx'
import { AuthenticatedUser } from '@/types/user.ts'
import { Outlet, createFileRoute, redirect } from '@tanstack/react-router'
import { z } from 'zod'

import { queryClient } from '@/lib/query-client.ts'

const searchSchema = z.object({
    query: z.string().optional(),
    page: z.number().optional(),
    perPage: z.number().optional(),
})

const AppLayout = () => (
    <>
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
