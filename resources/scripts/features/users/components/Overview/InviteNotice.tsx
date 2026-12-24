import {
    type UserInvite,
    revokeInvite,
    sendInvite,
    userQueries,
} from '@/features/users/api.ts'
import InviteLinkDialog from '@/features/users/components/InviteLinkDialog.tsx'
import useCanManageUser from '@/features/users/hooks/use-can-manage-user.ts'
import type { AdminUserDetail } from '@/types/admin/user.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { format } from 'date-fns'
import { useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import {
    Alert,
    AlertAction,
    AlertDescription,
    AlertTitle,
} from '@/components/ui/Alert'
import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import { toast } from '@/components/ui/Toast'

/**
 * The account's invite, while it has one: when the link lapses, with Resend
 * (a new link, which stops the old one working) and, while it's still live,
 * Revoke.
 */
const InviteNotice = ({ user }: { user: AdminUserDetail }) => {
    const { t } = useLingui()
    const confirm = useConfirmationStore(store => store.confirm)
    const [sent, setSent] = useState<UserInvite | null>(null)
    const canManage = useCanManageUser(user.id)

    const refresh = () =>
        queryClient.invalidateQueries({
            queryKey: userQueries.detail(user.id).queryKey,
        })

    const resend = useMutation({
        mutationFn: () => sendInvite(user.id),
        onSuccess: async invite => {
            setSent(invite)
            await refresh()
        },
        onError: e =>
            toast.add({
                title: t`Couldn't send the invite`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    const revoke = useMutation({
        mutationFn: () => revokeInvite(user.id),
        onSuccess: async () => {
            toast.add({ title: t`Invite revoked`, type: 'success' })
            await refresh()
        },
        onError: e =>
            toast.add({
                title: t`Couldn't revoke the invite`,
                description: getApiErrorReason(e),
                type: 'error',
            }),
    })

    if (!user.inviteExpiresAt && !sent) return null

    const expiresAt = user.inviteExpiresAt
        ? new Date(user.inviteExpiresAt)
        : null
    const expired = expiresAt !== null && expiresAt < new Date()

    const expiresOn = expiresAt && format(expiresAt, 'PP')

    const confirmRevoke = async () => {
        const name = isolate(user.name)
        const confirmed = await confirm({
            title: t`Revoke the invite for ${name}?`,
            description: t`The link stops working.`,
            confirmText: t`Revoke`,
            confirmButton: { variant: 'destructive' },
        })

        if (confirmed) revoke.mutate()
    }

    return (
        <>
            {expiresAt && (
                <Alert variant={expired ? 'warning' : 'info'}>
                    <AlertTitle>
                        {expired ? t`Invite expired` : t`Invite pending`}
                    </AlertTitle>
                    <AlertDescription>
                        {expired
                            ? t`The link expired on ${expiresOn}.`
                            : t`The link expires on ${expiresOn}.`}
                    </AlertDescription>
                    {canManage && (
                        <AlertAction>
                            {!expired && (
                                <Button
                                    variant={'ghost'}
                                    size={'sm'}
                                    loading={revoke.isPending}
                                    onClick={confirmRevoke}
                                >
                                    <Trans>Revoke</Trans>
                                </Button>
                            )}
                            <Button
                                variant={'outline'}
                                size={'sm'}
                                loading={resend.isPending}
                                onClick={() => resend.mutate()}
                            >
                                <Trans>Resend invite</Trans>
                            </Button>
                        </AlertAction>
                    )}
                </Alert>
            )}
            <InviteLinkDialog
                invite={sent}
                title={t`Invite sent`}
                onClose={() => setSent(null)}
            />
        </>
    )
}

export default InviteNotice
