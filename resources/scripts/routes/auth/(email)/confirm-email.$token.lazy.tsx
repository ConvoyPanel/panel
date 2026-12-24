import { useUser } from '@/features/auth/api.ts'
import { emailConfirmationQuery } from '@/features/auth/email-confirmation.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconLinkOff, IconMailCheck } from '@tabler/icons-react'
import { useQuery } from '@tanstack/react-query'
import { Link, createLazyFileRoute } from '@tanstack/react-router'

import { buttonVariants } from '@/components/ui/Button'
import { CardContent } from '@/components/ui/Card'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import Spinner from '@/components/ui/Spinner.tsx'

/** Where the link in the email to an account's new address leads. */
const ConfirmEmail = () => {
    const { t } = useLingui()
    const { token } = Route.useParams()
    const {
        data: email,
        error,
        isPending,
    } = useQuery(emailConfirmationQuery(token))

    if (isPending) {
        return (
            <CardContent className={'flex justify-center py-16'}>
                <Spinner className={'size-6'} />
            </CardContent>
        )
    }

    return (
        <CardContent>
            <SimpleEmptyState
                illustration={'none'}
                icon={email ? IconMailCheck : IconLinkOff}
                title={email ? t`Email changed` : t`Link no longer valid`}
                headingLevel={1}
                description={
                    email ? (
                        <Trans>
                            You now sign in with <bdi>{email}</bdi>.
                        </Trans>
                    ) : (
                        getApiErrorReason(error)
                    )
                }
                action={<Continue />}
            />
        </CardContent>
    )
}

const Continue = () => {
    const { data: user } = useUser()

    return user ? (
        <Link
            to={'/account'}
            className={buttonVariants({ variant: 'outline' })}
        >
            <Trans>Go to your profile</Trans>
        </Link>
    ) : (
        <Link
            to={'/auth/login'}
            className={buttonVariants({ variant: 'outline' })}
        >
            <Trans>Sign in</Trans>
        </Link>
    )
}

export const Route = createLazyFileRoute('/auth/(email)/confirm-email/$token')({
    component: ConfirmEmail,
})
