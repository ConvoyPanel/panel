import { Trans } from '@lingui/react/macro'
import { IconDeviceMobile } from '@tabler/icons-react'

import { Badge } from '@/components/ui/Badge'
import { CardContent, CardRow } from '@/components/ui/Card'

/** The authenticator app that is set up, the way a passkey is listed next door. */
const AuthenticatorStatus = () => (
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

export default AuthenticatorStatus
