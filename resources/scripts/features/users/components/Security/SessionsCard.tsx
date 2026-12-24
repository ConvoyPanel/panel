import type { Session } from '@/features/account/sessions/api.ts'
import CredentialCard from '@/features/users/components/Security/CredentialCard.tsx'
import {
    revokeUserSession,
    revokeUserSessions,
    useUserSessions,
    userCredentialQueries,
} from '@/features/users/credentials/api.ts'
import useCanManageUser from '@/features/users/hooks/use-can-manage-user.ts'
import useCredentialRevocation from '@/features/users/hooks/use-credential-revocation.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconDeviceDesktop } from '@tabler/icons-react'
import { formatDistanceToNow } from 'date-fns'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import { toast } from '@/components/ui/Toast'

interface Props {
    userId: number
}

/** The browsers signed in to the account, each of which can be signed out. */
const SessionsCard = ({ userId }: Props) => {
    const { t } = useLingui()
    const {
        data: sessions,
        isLoading,
        isError,
        refetch,
    } = useUserSessions(userId)
    const confirm = useConfirmationStore(state => state.confirm)
    const queryKey = userCredentialQueries.sessions(userId).queryKey
    const mutate = useQueryMutator<Session[]>(queryKey)

    const canManage = useCanManageUser(userId)

    const revoke = useCredentialRevocation<Session>({
        queryKey,
        remove: session => revokeUserSession(userId, session.id),
        question: session => {
            const device = session.device

            return t`Sign out ${device}?`
        },
        successTitle: t`Session signed out`,
        errorTitle: t`Couldn't sign out the session`,
        description: () =>
            t`This session will stop working immediately. The device has to sign in again.`,
        confirmText: t`Sign out`,
    })

    const revokeAll = async () => {
        const confirmed = await confirm({
            title: t`Sign out every session?`,
            description: t`Every device signed in to this account has to sign in again, including any that chose "remember me".`,
            confirmText: t`Sign out all`,
            confirmButton: { variant: 'destructive' },
            action: () => revokeUserSessions(userId),
            actionError: t`Couldn't sign out the sessions`,
        })
        if (!confirmed) return

        toast.add({ title: t`Every session signed out`, type: 'success' })
        await mutate(() => [], false)
    }

    return (
        <CredentialCard
            title={t`Sessions`}
            icon={IconDeviceDesktop}
            isLoading={isLoading}
            isError={isError}
            onRetry={refetch}
            emptyTitle={t`No sessions`}
            items={sessions}
            rowKey={session => session.id}
            name={session => {
                const { device } = session

                // Somebody of the staff, with "Sign in as".
                return session.isStaff ? t`Staff, ${device}` : device
            }}
            details={[
                session => session.ipAddress ?? t`Unknown address`,
                session => {
                    const when = formatDistanceToNow(session.lastActiveAt, {
                        addSuffix: true,
                    })

                    return t`Active ${when}`
                },
            ]}
            revokeLabel={t`Sign out`}
            onRevoke={canManage ? revoke : undefined}
            action={
                canManage && sessions && sessions.length > 0 ? (
                    <Button
                        type={'button'}
                        variant={'outline'}
                        size={'sm'}
                        onClick={revokeAll}
                    >
                        <Trans>Sign out all</Trans>
                    </Button>
                ) : undefined
            }
        />
    )
}

export default SessionsCard
