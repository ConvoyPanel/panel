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
import { IconFingerprint } from '@tabler/icons-react'
import { format, formatDistanceToNow } from 'date-fns'

interface Props {
    userId: number
}

const PasskeysCard = ({ userId }: Props) => {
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
        question: passkey => `Revoke ${isolate(passkey.name)}?`,
        successTitle: 'Passkey revoked',
        errorTitle: "Couldn't revoke the passkey",
        nameOf: () => 'This passkey',
        consequence:
            'Only the account holder can add a replacement, from their own device.',
    })

    return (
        <CredentialCard
            title={'Passkeys'}
            icon={IconFingerprint}
            isLoading={isLoading}
            isError={isError}
            onRetry={refetch}
            emptyTitle={'No passkeys'}
            items={passkeys}
            rowKey={passkey => passkey.id}
            name={passkey => passkey.name}
            details={[
                passkey => `Added ${format(passkey.createdAt, 'MMM d, yyyy')}`,
                passkey =>
                    passkey.lastUsedAt
                        ? `Used ${formatDistanceToNow(passkey.lastUsedAt, { addSuffix: true })}`
                        : 'Never used',
            ]}
            revokeLabel={'Revoke'}
            onRevoke={canManage ? revoke : undefined}
        />
    )
}

export default PasskeysCard
