import UserApiKeysCard from '@/features/users/components/Security/UserApiKeysCard.tsx'
import { useUserApiKeys } from '@/features/users/credentials/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'

import ListPage from '@/components/ui/ListPage'

const UserApiKeys = () => {
    const { t } = useLingui()
    const { userId } = Route.useParams()
    const { data: keys, isError } = useUserApiKeys(Number(userId))

    // An admin cannot issue a key for the account, so there is no action.
    return (
        <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
            <ListPage
                title={<Trans>API keys</Trans>}
                count={keys?.length}
                isLoading={!keys && !isError}
                empty={{ illustration: 'key', title: t`No API keys` }}
            >
                <UserApiKeysCard userId={Number(userId)} />
            </ListPage>
        </div>
    )
}

export const Route = createLazyFileRoute('/_app/admin/users/$userId/api-keys')({
    component: UserApiKeys,
})
