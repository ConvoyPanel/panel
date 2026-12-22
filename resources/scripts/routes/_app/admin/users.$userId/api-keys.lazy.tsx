import UserApiKeysCard from '@/features/users/components/Security/UserApiKeysCard.tsx'
import { useUserApiKeys } from '@/features/users/credentials/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'

import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { Heading } from '@/components/ui/Typography'

const UserApiKeys = () => {
    const { t } = useLingui()
    const { userId } = Route.useParams()
    const { data: keys } = useUserApiKeys(Number(userId))

    // The account has issued none: the empty state is the page (Empty
    // board). An admin cannot issue one for it, so there is no action.
    if (keys && keys.length === 0) {
        return (
            <SimpleEmptyState
                page
                illustration={'key'}
                title={t`No API keys`}
            />
        )
    }

    return (
        <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
            <Heading>
                <Trans>API keys</Trans>
            </Heading>
            <UserApiKeysCard userId={Number(userId)} />
        </div>
    )
}

export const Route = createLazyFileRoute('/_app/admin/users/$userId/api-keys')({
    component: UserApiKeys,
})
