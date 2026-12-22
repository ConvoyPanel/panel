import { useLingui } from '@lingui/react/macro'

import { SimpleEmptyState } from '@/components/ui/EmptyStates'

/**
 * What a suspended server shows in place of every page: the whole content
 * area is the state (Empty board), since nothing on the server can be used.
 */
const SuspendedServer = () => {
    const { t } = useLingui()

    return (
        <SimpleEmptyState
            page
            illustration={'alert'}
            title={t`This server is suspended`}
            description={t`Contact your provider to get access back.`}
        />
    )
}

export default SuspendedServer
