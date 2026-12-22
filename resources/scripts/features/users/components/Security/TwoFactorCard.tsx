import { useUser, userQueries } from '@/features/users/api.ts'
import { CredentialGlyph } from '@/features/users/components/Security/CredentialCard.tsx'
import { disableUserTwoFactor } from '@/features/users/credentials/api.ts'
import useCanManageUser from '@/features/users/hooks/use-can-manage-user.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconShieldLock } from '@tabler/icons-react'
import { useMutation } from '@tanstack/react-query'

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
 * The authenticator app as one row: on or off, and the way to turn it off.
 *
 * The disable is the lockout-recovery control, for someone who has lost the
 * device and cannot get far enough into the panel to clear it themselves.
 * There is deliberately no way to turn it on from here: an admin cannot scan
 * someone else's QR code, and a second factor nobody holds is worse than none.
 */
const TwoFactorCard = ({ userId }: Props) => {
    const { t } = useLingui()
    const confirm = useConfirmationStore(state => state.confirm)
    const { data: user } = useUser(userId)
    const canManage = useCanManageUser(userId)

    const { mutate: disable, isPending } = useMutation({
        mutationFn: () => disableUserTwoFactor(userId),
        onSuccess: async () => {
            toast.add({ title: t`Two-factor turned off`, type: 'success' })
            await queryClient.invalidateQueries({ queryKey: userQueries.all() })
        },
        onError: () =>
            toast.add({
                title: t`Couldn't turn off two-factor`,
                type: 'error',
            }),
    })

    const handleDisable = async () => {
        const confirmed = await confirm({
            title: t`Turn off two-factor?`,
            description: t`Recovery codes are cleared too, unless a passkey remains.`,
            confirmText: t`Turn off`,
            confirmButton: { variant: 'destructive' },
        })

        if (confirmed) disable()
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
                            <Trans>Authenticator app</Trans>
                        </span>
                    </span>
                    {!user ? (
                        <Skeleton className={'h-5 w-16'} />
                    ) : user.twoFactorEnabled ? (
                        <span className={'flex items-center gap-3'}>
                            <span className={'text-muted-foreground'}>
                                <Trans>On</Trans>
                            </span>
                            {canManage && (
                                <Button
                                    size={'sm'}
                                    variant={'destructiveOutline'}
                                    loading={isPending}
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
