import { Route as ClientDashboardRoute } from '@/routes/_app/_dashboard.tsx'
import { Route as AdminDashboardRoute } from '@/routes/_app/admin/_dashboard.tsx'
import { isUnreachableError } from '@/utils/http.ts'
import { Trans } from '@lingui/react/macro'
import {
    ErrorComponentProps,
    Link,
    useLocation,
    useRouter,
} from '@tanstack/react-router'

import { isChunkError } from '@/lib/page-chunks.ts'

import ErrorPageLayout, {
    ErrorCode,
    ErrorDescription,
    ErrorFooter,
    ErrorTitle,
} from '@/components/layouts/ErrorPageLayout.tsx'

import { Button, buttonVariants } from '@/components/ui/Button'

import { MissingPageState, UnreachableState } from './PageErrorState.tsx'

const ErrorComponent = ({ error, reset }: ErrorComponentProps) => {
    const router = useRouter()
    const isAdmin = useLocation({
        select: location => location.pathname,
    }).startsWith('/admin')

    if (isChunkError(error)) return <MissingPageState />

    // Loads the page again, which also clears an error from its route.
    if (isUnreachableError(error)) {
        return <UnreachableState onRetry={() => router.invalidate()} />
    }

    console.error(error)

    return (
        <ErrorPageLayout>
            <ErrorCode>
                <Trans>Error</Trans>
            </ErrorCode>
            <ErrorTitle>
                <Trans>Something went wrong</Trans>
            </ErrorTitle>
            <ErrorDescription>{error.message}</ErrorDescription>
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
                <Button onClick={reset} variant={'ghost'}>
                    <Trans>Retry</Trans>
                </Button>
            </ErrorFooter>
        </ErrorPageLayout>
    )
}

export default ErrorComponent
