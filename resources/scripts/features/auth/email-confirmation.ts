import { currentUserQueries } from '@/features/auth/api.ts'
import EmailConfirmationController from '@/wayfinder/actions/App/Http/Controllers/Auth/EmailConfirmationController'
import { queryOptions } from '@tanstack/react-query'

import { type DataResponse, apiFetch } from '@/lib/api'
import { queryClient } from '@/lib/query-client.ts'

const confirmEmail = async (token: string): Promise<string> => {
    const { data } = await apiFetch<DataResponse<{ email: string }>>(
        EmailConfirmationController(token)
    )
    // Somebody who is signed in here sees the new address on their account.
    void queryClient.invalidateQueries({ queryKey: currentUserQueries.all() })

    return data.email
}

/**
 * Opens the link sent to an account's new email, and answers with that
 * address. A query and not a mutation, because opening the page is the
 * confirmation, and it has to happen once: the link works a single time.
 */
export const emailConfirmationQuery = (token: string) =>
    queryOptions({
        queryKey: ['auth', 'email-confirmation', token] as const,
        queryFn: () => confirmEmail(token),
        retry: false,
        staleTime: Infinity,
        gcTime: Infinity,
    })
