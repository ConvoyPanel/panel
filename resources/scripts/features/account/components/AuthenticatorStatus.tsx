import { useIsAuthenticatorEnabled } from '@/features/account/authenticator/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconAsteriskSimple, IconDeviceMobile } from '@tabler/icons-react'

import { Badge } from '@/components/ui/Badge'
import { CardContent, CardRow } from '@/components/ui/Card'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'

/**
 * The body of the Authenticator dialog: what state the account is in, and
 * nothing else.
 *
 * The enabled state used to be a bare <p>Authenticator is enabled</p> above a
 * hand-spaced `mt-3 flex justify-end` button row, the only place in the dialog
 * family that put its actions in the body instead of a footer, which is what
 * made it read as unfinished. Actions now live in AuthenticatorMainDialog's
 * ResponsiveDialogFooter, and the status is a row in a white card, the same
 * shape a passkey renders as one dialog over.
 */
const AuthenticatorStatus = () => {
    const { t } = useLingui()
    const { data: isEnabled, isLoading } = useIsAuthenticatorEnabled()

    if (isLoading) {
        return <Skeleton className={'h-14 w-full'} />
    }

    if (!isEnabled) {
        return (
            <SimpleEmptyState
                illustration={'none'}
                icon={IconAsteriskSimple}
                title={t`Not set up`}
            />
        )
    }

    return (
        <CardContent variant={'rows'}>
            <CardRow>
                <span className={'flex min-w-0 items-center gap-3'}>
                    <span
                        aria-hidden
                        className={
                            'bg-hover text-muted-foreground grid size-6 shrink-0 place-items-center rounded-[5px]'
                        }
                    >
                        <IconDeviceMobile className={'size-4'} stroke={1.75} />
                    </span>
                    <span className={'text-foreground font-medium'}>
                        <Trans>Authenticator app</Trans>
                    </span>
                </span>
                <Badge variant={'success'}>
                    <Trans>On</Trans>
                </Badge>
            </CardRow>
        </CardContent>
    )
}

export default AuthenticatorStatus
