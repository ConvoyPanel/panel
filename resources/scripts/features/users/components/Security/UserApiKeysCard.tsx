import {
    type ApiKey,
    apiKeyScopeLabel,
} from '@/features/account/api-keys/api.ts'
import {
    describeTokenExpiry,
    isTokenExpired,
} from '@/features/tokens/expiry.ts'
import CredentialCard from '@/features/users/components/Security/CredentialCard.tsx'
import {
    revokeUserApiKey,
    useUserApiKeys,
    userCredentialQueries,
} from '@/features/users/credentials/api.ts'
import useCanManageUser from '@/features/users/hooks/use-can-manage-user.ts'
import useCredentialRevocation from '@/features/users/hooks/use-credential-revocation.ts'
import { isolate } from '@/utils/bidi.ts'
import { useLingui } from '@lingui/react/macro'
import { IconKey } from '@tabler/icons-react'
import { formatDistanceToNow } from 'date-fns'

interface Props {
    userId: number
}

const scopeLabel = apiKeyScopeLabel

/** The keys this account issued itself. Panel-wide tokens are under API tokens. */
const UserApiKeysCard = ({ userId }: Props) => {
    const { t } = useLingui()
    const { data: keys, isLoading, isError, refetch } = useUserApiKeys(userId)

    const canManage = useCanManageUser(userId)

    const revoke = useCredentialRevocation<ApiKey>({
        queryKey: userCredentialQueries.apiKeys(userId).queryKey,
        remove: key => revokeUserApiKey(userId, key.id),
        question: key => {
            const name = isolate(key.name)

            return t`Revoke ${name}?`
        },
        successTitle: t`API key revoked`,
        errorTitle: t`Couldn't revoke the API key`,
        description: () =>
            t`This key will stop working immediately. Anything using it loses access to the API.`,
    })

    return (
        <CredentialCard
            title={t`API keys`}
            labels={[t`Name`, t`Access`, t`Last used`, t`Expires`]}
            icon={IconKey}
            isLoading={isLoading}
            isError={isError}
            onRetry={refetch}
            emptyTitle={t`No API keys`}
            items={keys}
            rowKey={key => key.id}
            name={key => key.name}
            details={[
                key => scopeLabel(key.abilities),
                ({ lastUsedAt }) => {
                    if (!lastUsedAt) return t`Never used`

                    const when = formatDistanceToNow(lastUsedAt, {
                        addSuffix: true,
                    })

                    return t`Used ${when}`
                },
                key => (
                    <span
                        className={
                            isTokenExpired(key.expiresAt)
                                ? 'text-danger-text'
                                : undefined
                        }
                    >
                        {describeTokenExpiry(key.expiresAt)}
                    </span>
                ),
            ]}
            revokeLabel={t`Revoke`}
            onRevoke={canManage ? revoke : undefined}
        />
    )
}

export default UserApiKeysCard
