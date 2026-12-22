import type { AdminUserDetail } from '@/types/admin/user.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { format, formatDistanceToNow } from 'date-fns'

import {
    Card,
    CardContent,
    CardDetail,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import CopyValue from '@/components/ui/CopyValue.tsx'
import Skeleton from '@/components/ui/Skeleton.tsx'

interface Props {
    user: AdminUserDetail | undefined
}

const None = () => (
    <span className={'text-faint font-normal'}>
        <Trans>None</Trans>
    </span>
)

/**
 * The account's facts as detail rows rather than tiles. Density is the point:
 * this is the card an operator reads while someone is on the phone.
 */
const AccountCard = ({ user }: Props) => {
    const { t } = useLingui()

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Account</Trans>
                </CardTitle>
            </CardHeader>
            {!user ? (
                <CardContent>
                    <Skeleton className={'h-96 w-full'} />
                </CardContent>
            ) : (
                <CardContent variant={'rows'} as={'dl'}>
                    <CardDetail label={t`User ID`}>
                        <CopyValue label={t`user ID`} value={String(user.id)} />
                    </CardDetail>
                    {user.externalId && (
                        <CardDetail label={t`External ID`}>
                            <CopyValue
                                label={t`external ID`}
                                value={user.externalId}
                            />
                        </CardDetail>
                    )}
                    <CardDetail label={t`Account`}>
                        {user.type === 'guest' ? t`Guest` : t`Customer`}
                    </CardDetail>
                    <CardDetail label={t`Role`}>
                        {user.adminRole?.name ?? <None />}
                    </CardDetail>
                    <CardDetail label={t`Created`}>
                        {user.createdAt ? (
                            format(new Date(user.createdAt), 'PP')
                        ) : (
                            <None />
                        )}
                    </CardDetail>
                    <CardDetail label={t`Last sign-in`}>
                        {user.lastLoginAt ? (
                            <>
                                {formatDistanceToNow(
                                    new Date(user.lastLoginAt),
                                    {
                                        addSuffix: true,
                                    }
                                )}
                                {user.lastLoginIp && (
                                    <span
                                        className={
                                            'text-muted-foreground font-normal'
                                        }
                                    >
                                        {' '}
                                        &middot; {user.lastLoginIp}
                                    </span>
                                )}
                            </>
                        ) : (
                            /* Not "never": the audit log is pruned on a window, so
                           a very old sign-in is indistinguishable from none. */
                            <span className={'text-faint font-normal'}>
                                <Trans>Not recorded</Trans>
                            </span>
                        )}
                    </CardDetail>
                    <CardDetail label={t`Two-factor`}>
                        {user.twoFactorEnabled
                            ? t`Authenticator app`
                            : user.passkeysCount > 0
                              ? t`Passkey only`
                              : t`Off`}
                    </CardDetail>
                    <CardDetail label={t`Passkeys`}>
                        {user.passkeysCount}
                    </CardDetail>
                    <CardDetail label={t`SSH keys`}>
                        {user.sshKeysCount}
                    </CardDetail>
                    <CardDetail label={t`API keys`}>
                        {user.apiKeysCount}
                    </CardDetail>
                    <CardDetail label={t`Linked logins`}>
                        {user.oauthConnectionsCount}
                    </CardDetail>
                </CardContent>
            )}
        </Card>
    )
}

export default AccountCard
