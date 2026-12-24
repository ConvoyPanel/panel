import { useUser, userQueries } from '@/features/users/api.ts'
import { CredentialGlyph } from '@/features/users/components/Security/CredentialCard.tsx'
import {
    disableUserTwoFactor,
    userCredentialQueries,
} from '@/features/users/credentials/api.ts'
import useCanManageUser from '@/features/users/hooks/use-can-manage-user.ts'
import { plural } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconShieldLock } from '@tabler/icons-react'

import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

interface Props {
    userId: number
}

/**
 * What signing in asks for after the password, and the way to turn it off for
 * someone who has lost it and can't get far enough into the panel to do it.
 *
 * There is deliberately no way to turn it on from here: an admin cannot scan
 * someone else's QR code, and a second factor nobody holds is worse than none.
 */
const TwoFactorCard = ({ userId }: Props) => {
    const { t } = useLingui()
    const confirm = useConfirmationStore(state => state.confirm)
    const { data: user } = useUser(userId)
    const canManage = useCanManageUser(userId)
    const passkeys = user?.passkeysCount ?? 0
    const hasApp = !!user?.twoFactorEnabled

    const handleDisable = async () => {
        const confirmed = await confirm({
            title: t`Turn off two-factor?`,
            description:
                passkeys > 0
                    ? t`Signing in asks only for the password then. ${plural(passkeys, { one: '# passkey and the recovery codes are removed.', other: '# passkeys and the recovery codes are removed.' })}`
                    : t`Signing in asks only for the password then. The recovery codes are removed.`,
            confirmText: t`Turn off`,
            confirmButton: { variant: 'destructive' },
            action: () => disableUserTwoFactor(userId),
            actionError: t`Couldn't turn off two-factor`,
        })

        if (!confirmed) return

        toast.add({ title: t`Two-factor turned off`, type: 'success' })
        await Promise.all([
            queryClient.invalidateQueries({ queryKey: userQueries.all() }),
            queryClient.invalidateQueries({
                queryKey: userCredentialQueries.passkeys(userId).queryKey,
            }),
        ])
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Two-factor</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent variant={'rows'}>
                <CardRow className={'min-h-12'}>
                    <span className={'flex min-w-0 items-center gap-3'}>
                        <CredentialGlyph icon={IconShieldLock} />
                        <span className={'text-foreground font-medium'}>
                            {!hasApp && passkeys > 0 ? (
                                <Trans>Passkey</Trans>
                            ) : (
                                <Trans>Authenticator app</Trans>
                            )}
                        </span>
                    </span>
                    {!user ? (
                        <Skeleton className={'h-5 w-16'} />
                    ) : hasApp || passkeys > 0 ? (
                        <span className={'flex items-center gap-3'}>
                            <span className={'text-muted-foreground'}>
                                <Trans>On</Trans>
                            </span>
                            {canManage && (
                                <Button
                                    size={'sm'}
                                    variant={'destructiveOutline'}
                                    onClick={handleDisable}
                                >
                                    <Trans>Turn off</Trans>
                                </Button>
                            )}
                        </span>
                    ) : (
                        <span className={'text-faint'}>
                            <Trans>Off</Trans>
                        </span>
                    )}
                </CardRow>
            </CardContent>
        </Card>
    )
}

export default TwoFactorCard
