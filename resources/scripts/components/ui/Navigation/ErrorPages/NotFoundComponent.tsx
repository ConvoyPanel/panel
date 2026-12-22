import { Route as ClientDashboardRoute } from '@/routes/_app/_dashboard.tsx'
import { Route as AdminDashboardRoute } from '@/routes/_app/admin/_dashboard.tsx'
import { Trans } from '@lingui/react/macro'
import { Link, useLocation, useRouter } from '@tanstack/react-router'

import ErrorPageLayout, {
    ErrorCode,
    ErrorDescription,
    ErrorFooter,
    ErrorTitle,
} from '@/components/layouts/ErrorPageLayout.tsx'

import { Button, buttonVariants } from '@/components/ui/Button'

const NotFoundComponent = () => {
    const router = useRouter()
    const isAdmin = useLocation({
        select: location => location.pathname,
    }).startsWith('/admin')

    return (
        <ErrorPageLayout>
            <ErrorCode>404</ErrorCode>
            <ErrorTitle>
                <Trans>Page not found</Trans>
            </ErrorTitle>
            <ErrorDescription>
                <Trans>Check the address and try again.</Trans>
            </ErrorDescription>
            <ErrorFooter>
                <Button onClick={() => router.history.back()}>
                    <Trans>Go back</Trans>
                </Button>
                <Link
                    to={
                        isAdmin
                            ? AdminDashboardRoute.to
                            : ClientDashboardRoute.to
                    }
                    className={buttonVariants({
                        variant: 'ghost',
                    })}
                >
                    <Trans>Home</Trans>
                </Link>
            </ErrorFooter>
        </ErrorPageLayout>
    )
}

export default NotFoundComponent
