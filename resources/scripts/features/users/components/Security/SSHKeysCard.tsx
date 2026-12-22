import { sshKeyAlgorithm } from '@/features/account/ssh-keys/api.ts'
import type { SSHKey } from '@/features/account/types.ts'
import CredentialCard from '@/features/users/components/Security/CredentialCard.tsx'
import {
    revokeUserSSHKey,
    useUserSSHKeys,
    userCredentialQueries,
} from '@/features/users/credentials/api.ts'
import useCanManageUser from '@/features/users/hooks/use-can-manage-user.ts'
import useCredentialRevocation from '@/features/users/hooks/use-credential-revocation.ts'
import { isolate } from '@/utils/bidi.ts'
import { useLingui } from '@lingui/react/macro'
import { IconKey } from '@tabler/icons-react'
import { format } from 'date-fns'

interface Props {
    userId: number
}

const SSHKeysCard = ({ userId }: Props) => {
    const { t } = useLingui()
    const { data: keys, isLoading, isError, refetch } = useUserSSHKeys(userId)

    const canManage = useCanManageUser(userId)

    const revoke = useCredentialRevocation<SSHKey>({
        queryKey: userCredentialQueries.sshKeys(userId).queryKey,
        remove: key => revokeUserSSHKey(userId, key.id),
        question: key => {
            const name = isolate(key.name)

            return t`Revoke ${name}?`
        },
        successTitle: t`SSH key revoked`,
        errorTitle: t`Couldn't revoke the SSH key`,
        description: () =>
            t`This key will stop working immediately. Servers it was already added to keep it until they are rebuilt.`,
    })

    return (
        <CredentialCard
            title={t`SSH keys`}
            icon={IconKey}
            isLoading={isLoading}
            isError={isError}
            onRetry={refetch}
            emptyTitle={t`No SSH keys`}
            items={keys}
            rowKey={key => key.id}
            name={key => key.name}
            details={[
                key => sshKeyAlgorithm(key.publicKey),
                key => {
                    const date = format(key.createdAt, 'PP')

                    return t`Added ${date}`
                },
            ]}
            revokeLabel={t`Revoke`}
            onRevoke={canManage ? revoke : undefined}
        />
    )
}

export default SSHKeysCard
