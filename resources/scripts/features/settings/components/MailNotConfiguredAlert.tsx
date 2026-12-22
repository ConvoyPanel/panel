import { useMailSettings } from '@/features/settings/api.ts'
import { Trans } from '@lingui/react/macro'
import { IconAlertTriangle } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'
import type { ReactNode } from 'react'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'
import { CardFooter } from '@/components/ui/Card'
import { StatusDot } from '@/components/ui/Status'

/**
 * Whether mail is set up, or `undefined` while that is still loading, so a
 * screen does not reflow around a warning that then turns out not to apply.
 */
export const useMailConfigured = () => {
    const { data: settings } = useMailSettings()

    return settings?.configured
}

/**
 * "Mail not set up" as a state in a tray's header (`CardAction`): a warning
 * dot and the short label (Settings board, Emails). Nothing once mail works.
 */
export const MailNotSetUpStatus = () => {
    const configured = useMailConfigured()

    return configured === false ? (
        <StatusDot tone={'warning'} strong>
            <Trans>Mail not set up</Trans>
        </StatusDot>
    ) : null
}

/**
 * The same tray's footer: what is not sent, and the way to set mail up. No
 * footer at all once mail works (Settings board, Emails).
 */
export const MailNotSetUpFooter = () => {
    const configured = useMailConfigured()

    return configured === false ? (
        <CardFooter>
            <span>
                <Trans>Nothing is sent until mail is set up</Trans>
            </span>
            <Button asChild variant={'outline'}>
                <Link to={'/admin/settings/mail'}>
                    <Trans>Set up mail</Trans>
                </Link>
            </Button>
        </CardFooter>
    ) : null
}

interface Props {
    /** What this screen loses without mail. One short sentence; the component supplies the rest. */
    children: ReactNode
}

/**
 * Warns that mail is not set up, on a screen where that costs someone
 * something and there is no tray header to carry the state (a dialog). A
 * settings tray uses `MailNotSetUpStatus` and `MailNotSetUpFooter` instead.
 *
 * Deliberately not on the mail settings screen itself: the form that sets
 * mail up already shows that it isn't. The consequence is passed in, because
 * this component knows mail is off and the caller knows what that means for
 * the thing it is about to do.
 */
const MailNotConfiguredAlert = ({ children }: Props) => {
    const configured = useMailConfigured()

    if (configured !== false) return null

    return (
        <Alert icon={<IconAlertTriangle />}>
            <AlertDescription>
                <Trans>
                    Mail isn't set up. {children}{' '}
                    <Link
                        to={'/admin/settings/mail'}
                        className={'underline underline-offset-4'}
                    >
                        Set up mail
                    </Link>
                    .
                </Trans>
            </AlertDescription>
        </Alert>
    )
}

export default MailNotConfiguredAlert
