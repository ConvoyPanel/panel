import { cacheUser, currentUserQueries } from '@/features/auth/api.ts'
import { redirectPath } from '@/features/auth/redirect.ts'
import { serverQueries } from '@/features/servers/api.ts'
import { AuthenticatedUser } from '@/types/user.ts'

import { queryClient } from '@/lib/query-client.ts'

/**
 * Where a sign-in goes: back to the page that asked for it, or the servers. An
 * admin who has none goes to the admin console, since on a new panel the
 * servers page is empty and says nothing about the console.
 *
 * OAuthController::landingPath() is the same rule for a sign-in that a provider
 * sends back.
 */
export const landingPath = async (redirectTo?: string) => {
    if (redirectTo) return redirectPath(redirectTo)

    try {
        await cacheUser()

        const user = queryClient.getQueryData<AuthenticatedUser>(
            currentUserQueries.all()
        )

        if (!user?.adminPermissions.includes('overview.read')) return '/'

        // The servers page's own first request, so it isn't made twice.
        const servers = await queryClient.fetchQuery(
            serverQueries.list({ page: 1, perPage: 20 })
        )

        return servers.pagination.total === 0 ? '/admin' : '/'
    } catch {
        return '/'
    }
}
