import type { OAuthConnection } from '@/features/account/oauth/api.ts'
import CredentialCard from '@/features/users/components/Security/CredentialCard.tsx'
import {
    revokeUserOAuthConnection,
    useUserOAuthConnections,
    userCredentialQueries,
} from '@/features/users/credentials/api.ts'
import useCanManageUser from '@/features/users/hooks/use-can-manage-user.ts'
import useCredentialRevocation from '@/features/users/hooks/use-credential-revocation.ts'
import { isolate } from '@/utils/bidi.ts'
import { IconPlugConnected } from '@tabler/icons-react'
import { formatDistanceToNow } from 'date-fns'

interface Props {
    userId: number
}

const OAuthConnectionsCard = ({ userId }: Props) => {
    const {
        data: connections,
        isLoading,
        isError,
        refetch,
    } = useUserOAuthConnections(userId)

    const canManage = useCanManageUser(userId)

    const revoke = useCredentialRevocation<OAuthConnection>({
        queryKey: userCredentialQueries.oauthConnections(userId).queryKey,
        remove: connection => revokeUserOAuthConnection(userId, connection.id),
        question: connection => `Unlink ${isolate(connection.label)}?`,
        successTitle: 'Login unlinked',
        errorTitle: "Couldn't unlink the login",
        nameOf: connection => `The ${isolate(connection.label)} login`,
        consequence:
            'The account can still sign in with its password, and can link the provider again.',
        confirmText: 'Unlink',
    })

    return (
        <CredentialCard
            title={'Linked logins'}
            icon={IconPlugConnected}
            isLoading={isLoading}
            isError={isError}
            onRetry={refetch}
            emptyTitle={'No linked logins'}
            items={connections}
            rowKey={connection => connection.id}
            name={connection => connection.label}
            details={[
                connection => connection.email ?? connection.name ?? 'Linked',
                connection =>
                    connection.lastUsedAt
                        ? `Used ${formatDistanceToNow(connection.lastUsedAt, { addSuffix: true })}`
                        : 'Never used',
            ]}
            revokeLabel={'Unlink'}
            onRevoke={canManage ? revoke : undefined}
        />
    )
}

export default OAuthConnectionsCard
