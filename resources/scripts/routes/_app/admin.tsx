import { currentUserQueries } from '@/features/auth/api.ts'
import {
    PageAccessError,
    holdsPages,
    openPages,
    usePageAccess,
} from '@/features/auth/page-access.ts'
import { AuthenticatedUser } from '@/types/user.ts'
import { useLingui } from '@lingui/react/macro'
import {
    type ErrorComponentProps,
    Navigate,
    createFileRoute,
    redirect,
    useLocation,
} from '@tanstack/react-router'

import { queryClient } from '@/lib/query-client.ts'

import AppLayout from '@/components/layouts/AppLayout.tsx'

import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import ErrorComponent from '@/components/ui/Navigation/ErrorPages/ErrorComponent.tsx'
import { flattenNav } from '@/components/ui/Navigation/Navigation.types.ts'

import { adminNav } from './admin/_dashboard.tsx'

/** A page the role doesn't include, beside the ones it does. */
const AdminError = (props: ErrorComponentProps) => {
    const { t } = useLingui()
    const canOpen = usePageAccess()
    const isLanding = useLocation().pathname === '/admin'

    if (!(props.error instanceof PageAccessError)) {
        return <ErrorComponent {...props} />
    }

    // The console opens on the dashboard, or on the first page the role has.
    const [first] = flattenNav(openPages(adminNav, canOpen))
    if (isLanding && first) return <Navigate to={first.path} replace />

    return (
        <AppLayout routes={adminNav}>
            <SimpleEmptyState
                page
                illustration={'shield'}
                title={t`Your role doesn’t include this page`}
            />
        </AppLayout>
    )
}

export const Route = createFileRoute('/_app/admin')({
    beforeLoad: ({ matches }) => {
        const user = queryClient.getQueryData<AuthenticatedUser>(
            currentUserQueries.all()
        )
        const held = user?.adminPermissions ?? []

        // Any admin role opens the door; which sections are behind it is the sidebar's and the
        // API's business. Gating this on `isRootAdmin` would have sent every narrower role
        // straight back to the client area.
        if (held.length === 0) {
            throw redirect({ to: '/' })
        }

        // Before any page's loader, so that nothing asks for what the API refuses.
        if (!holdsPages(held, matches)) throw new PageAccessError()
    },
    errorComponent: AdminError,
})
