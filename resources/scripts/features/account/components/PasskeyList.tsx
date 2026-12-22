import Passkey from '@/features/account/components/Passkey.tsx'
import { usePasskeys } from '@/features/account/passkeys/api.ts'
import { useLingui } from '@lingui/react/macro'
import { IconKey } from '@tabler/icons-react'

import { CardContent } from '@/components/ui/Card'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'

const PasskeyList = () => {
    const { t } = useLingui()
    const { data, isPending, isError, refetch } = usePasskeys()

    // isPending, not isLoading: the query is disabled until identity is
    // confirmed, and a disabled query is pending-but-not-fetching. isLoading is
    // false there, which dropped straight through to the "No passkeys" empty
    // state, rendered behind the identity gate, since a nested dialog leaves
    // its parent visible. The skeleton is the honest thing to show while gated.
    if (isPending) {
        return <Skeleton className={'h-24 w-full'} />
    }

    if (isError && !data) {
        return <CollectionErrorState onRetry={refetch} />
    }

    if (!data || data?.length === 0) {
        return (
            <SimpleEmptyState
                illustration={'none'}
                icon={IconKey}
                title={t`No passkeys`}
            />
        )
    }

    // One white card of rows divided by hairlines, the same as a list on the
    // page.
    return (
        <CardContent variant={'rows'} role={'list'}>
            {data.map(passkey => (
                <Passkey key={passkey.id} passkey={passkey} />
            ))}
        </CardContent>
    )
}

export default PasskeyList
