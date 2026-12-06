import { ReactNode } from 'react'

import { CardRow } from '@/components/ui/Card'

interface Props {
    title: string
    /** A short hint under the title, only when it says something to act on. */
    description?: ReactNode
    /** Where it stands, in muted text before the action ("On", "Off"). */
    status?: ReactNode
    /** The 28px button that opens this method's dialog. */
    action?: ReactNode
}

/**
 * One way of signing in, as a row of the Sign-in card: its name on the left,
 * its state and the button that manages it on the right. Rows are divided by
 * the card's hairlines (`CardContent variant='rows'`).
 */
const AuthSetting = ({ title, description, status, action }: Props) => (
    <CardRow>
        <div className={'flex min-w-0 flex-col'}>
            <span className={'text-foreground font-medium'}>{title}</span>
            {description && (
                <span className={'text-hint text-muted-foreground'}>
                    {description}
                </span>
            )}
        </div>
        <div className={'flex shrink-0 items-center gap-3'}>
            {status && (
                <span className={'text-muted-foreground'}>{status}</span>
            )}
            {action}
        </div>
    </CardRow>
)

export default AuthSetting
