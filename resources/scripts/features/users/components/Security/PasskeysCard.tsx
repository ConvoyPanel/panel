import type { Passkey } from '@/features/account/types.ts'
import CredentialCard from '@/features/users/components/Security/CredentialCard.tsx'
import {
    revokeUserPasskey,
    useUserPasskeys,
    userCredentialQueries,
} from '@/features/users/credentials/api.ts'
import useCanManageUser from '@/features/users/hooks/use-can-manage-user.ts'
import useCredentialRevocation from '@/features/users/hooks/use-credential-revocation.ts'
import { isolate } from '@/utils/bidi.ts'
import { useLingui } from '@lingui/react/macro'
import { IconFingerprint } from '@tabler/icons-react'
import { format, formatDistanceToNow } from 'date-fns'

interface Props {
    userId: number
}

const PasskeysCard = ({ userId }: Props) => {
    const { t } = useLingui()
    const {
        data: passkeys,
        isLoading,
        isError,
        refetch,
    } = useUserPasskeys(userId)

    const canManage = useCanManageUser(userId)

    const revoke = useCredentialRevocation<Passkey>({
        queryKey: userCredentialQueries.passkeys(userId).queryKey,
        remove: passkey => revokeUserPasskey(userId, passkey.id),
        question: passkey => {
            const name = isolate(passkey.name)

            return t`Revoke ${name}?`
        },
        successTitle: t`Passkey revoked`,
        errorTitle: t`Couldn't revoke the passkey`,
        description: () =>
            t`This passkey will stop working immediately. Only the account holder can add a replacement, from their own device.`,
    })

    return (
        <CredentialCard
            title={t`Passkeys`}
            icon={IconFingerprint}
            isLoading={isLoading}
            isError={isError}
            onRetry={refetch}
            emptyTitle={t`No passkeys`}
            items={passkeys}
            rowKey={passkey => passkey.id}
            name={passkey => passkey.name}
            details={[
                passkey => {
                    const date = format(passkey.createdAt, 'PP')

                    return t`Added ${date}`
                },
                ({ lastUsedAt, formerAddress }) => {
                    if (formerAddress) {
                        return t`Works only on ${formerAddress}, the panel's old address`
                    }
                    if (!lastUsedAt) return t`Never used`

                    const when = formatDistanceToNow(lastUsedAt, {
                        addSuffix: true,
                    })

                    return t`Used ${when}`
                },
            ]}
            revokeLabel={t`Revoke`}
            onRevoke={canManage ? revoke : undefined}
        />
    )
}

export default PasskeysCard
