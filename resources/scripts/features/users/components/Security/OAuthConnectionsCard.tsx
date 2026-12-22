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
import { useLingui } from '@lingui/react/macro'
import { IconPlugConnected } from '@tabler/icons-react'
import { formatDistanceToNow } from 'date-fns'

interface Props {
    userId: number
}

const OAuthConnectionsCard = ({ userId }: Props) => {
    const { t } = useLingui()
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
        question: connection => {
            const provider = isolate(connection.label)

            return t`Unlink ${provider}?`
        },
        successTitle: t`Login unlinked`,
        errorTitle: t`Couldn't unlink the login`,
        description: connection => {
            const provider = isolate(connection.label)

            return t`The ${provider} login will stop working immediately. The account can still sign in with its password, and can link the provider again.`
        },
        confirmText: t`Unlink`,
    })

    return (
        <CredentialCard
            title={t`Linked logins`}
            icon={IconPlugConnected}
            isLoading={isLoading}
            isError={isError}
            onRetry={refetch}
            emptyTitle={t`No linked logins`}
            items={connections}
            rowKey={connection => connection.id}
            name={connection => connection.label}
            details={[
                connection => connection.email ?? connection.name ?? t`Linked`,
                ({ lastUsedAt }) => {
                    if (!lastUsedAt) return t`Never used`

                    const when = formatDistanceToNow(lastUsedAt, {
                        addSuffix: true,
                    })

                    return t`Used ${when}`
                },
            ]}
            revokeLabel={t`Unlink`}
            onRevoke={canManage ? revoke : undefined}
        />
    )
}

export default OAuthConnectionsCard
