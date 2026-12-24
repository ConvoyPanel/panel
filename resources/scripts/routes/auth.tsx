import { openPath } from '@/features/auth/after-sign-in.ts'
import { cacheUser, currentUserQueries } from '@/features/auth/api.ts'
import { redirectPath } from '@/features/auth/redirect.ts'
import useTitle from '@/hooks/use-title.ts'
import { AuthenticatedUser } from '@/types/user.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconCompassOff } from '@tabler/icons-react'
import { Link, Outlet, createFileRoute, redirect } from '@tanstack/react-router'
import { ReactNode } from 'react'
import { z } from 'zod'

import { queryClient } from '@/lib/query-client.ts'

import LogoWithName from '@/components/ui/Branding/LogoWithName.tsx'
import { buttonVariants } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import ThemeToggle from '@/components/ui/ThemeToggle.tsx'

/**
 * The auth screens' frame: one centered column on the white page, the Convoy
 * mark and wordmark over a tray, and a quiet theme toggle under it.
 *
 * The column stays at sm:w-96: the card holds two 36px fields and a button,
 * and more width is dead space (docs/card-design.md, "Auth screens"). It is
 * top-aligned rather than centered, so a form that grows (a password's
 * criteria, an error) grows downwards instead of moving the whole column.
 */
const AuthColumn = ({ children }: { children: ReactNode }) => (
    <main className={'bg-background flex min-h-svh justify-center px-4'}>
        <div
            className={
                'flex w-full flex-col items-center gap-6 pt-12 pb-12 sm:w-96 sm:pt-[16vh]'
            }
        >
            <LogoWithName />
            <Card className={'w-full'}>{children}</Card>
            <ThemeToggle
                variant={'ghost'}
                size={'icon-sm'}
                className={'text-faint'}
            />
        </div>
    </main>
)

const AuthLayout = () => {
    useTitle()

    return (
        <AuthColumn>
            <Outlet />
        </AuthColumn>
    )
}

const NotFound = () => {
    const { t } = useLingui()

    return (
        <AuthColumn>
            <CardContent>
                <SimpleEmptyState
                    illustration={'none'}
                    icon={IconCompassOff}
                    title={t`Page not found`}
                    headingLevel={1}
                    action={
                        <Link
                            to={'/auth/login'}
                            className={buttonVariants({ variant: 'outline' })}
                        >
                            <Trans>Back to sign in</Trans>
                        </Link>
                    }
                />
            </CardContent>
        </AuthColumn>
    )
}

export const Route = createFileRoute('/auth')({
    // The page that asked to sign in, carried along by every page here.
    validateSearch: z.object({ redirect: z.string().optional() }),
    beforeLoad: async ({ location, search }) => {
        await cacheUser().catch(_ => {})

        const user = queryClient.getQueryData<AuthenticatedUser>(
            currentUserQueries.all()
        )

        // An invitation says who it is for, and who is signed in, by itself. The
        // link to a new email works for somebody who is signed in too.
        const isOpenToAll = ['/auth/invite/', '/auth/confirm-email/'].some(
            path => location.pathname.startsWith(path)
        )

        if (user !== undefined && !isOpenToAll) {
            throw redirect(openPath(redirectPath(search.redirect)))
        }
    },
    component: AuthLayout,
    notFoundComponent: NotFound,
})
