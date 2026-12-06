import type { AdminUserDetail } from '@/types/admin/user.ts'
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

const None = () => <span className={'text-faint font-normal'}>None</span>

/**
 * The account's facts as detail rows rather than tiles. Density is the point:
 * this is the card an operator reads while someone is on the phone.
 */
const AccountCard = ({ user }: Props) => (
    <Card>
        <CardHeader>
            <CardTitle>Account</CardTitle>
        </CardHeader>
        {!user ? (
            <CardContent>
                <Skeleton className={'h-96 w-full'} />
            </CardContent>
        ) : (
            <CardContent variant={'rows'} as={'dl'}>
                <CardDetail label={'User ID'}>
                    <CopyValue label={'user ID'} value={String(user.id)} />
                </CardDetail>
                {user.externalId && (
                    <CardDetail label={'External ID'}>
                        <CopyValue
                            label={'external ID'}
                            value={user.externalId}
                        />
                    </CardDetail>
                )}
                <CardDetail label={'Account'}>
                    {user.type === 'guest' ? 'Guest' : 'Customer'}
                </CardDetail>
                <CardDetail label={'Role'}>
                    {user.adminRole?.name ?? <None />}
                </CardDetail>
                <CardDetail label={'Created'}>
                    {user.createdAt ? (
                        format(new Date(user.createdAt), 'PP')
                    ) : (
                        <None />
                    )}
                </CardDetail>
                <CardDetail label={'Last sign-in'}>
                    {user.lastLoginAt ? (
                        <>
                            {formatDistanceToNow(new Date(user.lastLoginAt), {
                                addSuffix: true,
                            })}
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
                            Not recorded
                        </span>
                    )}
                </CardDetail>
                <CardDetail label={'Two-factor'}>
                    {user.twoFactorEnabled
                        ? 'Authenticator app'
                        : user.passkeysCount > 0
                          ? 'Passkey only'
                          : 'Off'}
                </CardDetail>
                <CardDetail label={'Passkeys'}>{user.passkeysCount}</CardDetail>
                <CardDetail label={'SSH keys'}>{user.sshKeysCount}</CardDetail>
                <CardDetail label={'API keys'}>{user.apiKeysCount}</CardDetail>
                <CardDetail label={'Linked logins'}>
                    {user.oauthConnectionsCount}
                </CardDetail>
            </CardContent>
        )}
    </Card>
)

export default AccountCard
