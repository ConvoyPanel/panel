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
        question: session => `Sign out ${session.device}?`,
        successTitle: 'Session signed out',
        errorTitle: "Couldn't sign out the session",
        nameOf: () => 'This session',
        consequence: 'The device has to sign in again.',
        confirmText: 'Sign out',
    })

    const revokeAll = async () => {
        const confirmed = await confirm({
            title: 'Sign out every session?',
            description:
                'Every device signed in to this account has to sign in again, including any that chose "remember me".',
            confirmText: 'Sign out all',
            confirmButton: { variant: 'destructive' },
        })
        if (!confirmed) return

        try {
            await revokeUserSessions(userId)
            await mutate(() => [], false)
            toast.add({ title: 'Every session signed out', type: 'success' })
        } catch {
            toast.add({
                title: "Couldn't sign out the sessions",
                type: 'error',
            })
        }
    }

    return (
        <CredentialCard
            title={'Sessions'}
            icon={IconDeviceDesktop}
            isLoading={isLoading}
            isError={isError}
            onRetry={refetch}
            emptyTitle={'No sessions'}
            items={sessions}
            rowKey={session => session.id}
            name={session => session.device}
            details={[
                session => session.ipAddress ?? 'Unknown address',
                session =>
                    `Active ${formatDistanceToNow(session.lastActiveAt, { addSuffix: true })}`,
            ]}
            revokeLabel={'Sign out'}
            onRevoke={canManage ? revoke : undefined}
            action={
                canManage && sessions && sessions.length > 0 ? (
                    <Button
                        type={'button'}
                        variant={'outline'}
                        size={'sm'}
                        onClick={revokeAll}
                    >
                        Sign out all
                    </Button>
                ) : undefined
            }
        />
    )
}

export default SessionsCard
