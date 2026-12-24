import { useServer } from '@/features/servers/detail/api.ts'
import { useLingui } from '@lingui/react/macro'

import { SimpleEmptyState } from '@/components/ui/EmptyStates'

/**
 * What a suspended server shows in place of every page: the whole content
 * area is the state (Empty board), since nothing on the server can be used.
 */
const SuspendedServer = () => {
    const { t } = useLingui()
    const { data: server } = useServer()

    return (
        <SimpleEmptyState
            page
            illustration={'alert'}
            title={t`This server is suspended`}
            description={
                <>
                    {server?.suspensionReason && (
                        <bdi className={'text-foreground block'}>
                            {server.suspensionReason}
                        </bdi>
                    )}
                    {t`Contact your provider to get access back.`}
                </>
            }
        />
    )
}

export default SuspendedServer
