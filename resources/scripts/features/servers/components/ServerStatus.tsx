import { lifecycleLabels } from '@/features/servers/lifecycle.ts'
import { Server, ServerLifecycle } from '@/types/server.ts'
import { Trans, useLingui } from '@lingui/react/macro'

import { Badge } from '@/components/ui/Badge'

import PowerStateBadge from './PowerStateBadge.tsx'

/**
 * What the server is doing, in one place: running or stopped, or the stage and
 * the suspension that say more than its power does. Conditions are pills: a
 * failure in red, work in progress in blue, a suspension in amber.
 */
const ServerStatus = ({ server }: { server: Server }) => {
    const { i18n } = useLingui()

    return server.lifecycle === ServerLifecycle.Ready && !server.suspendedAt ? (
        <PowerStateBadge
            state={server.powerState}
            className='text-muted-foreground'
        />
    ) : (
        <span className='flex items-center gap-1.5'>
            {server.lifecycle !== ServerLifecycle.Ready && (
                <Badge
                    variant={
                        server.lifecycle.endsWith('_failed') ? 'danger' : 'info'
                    }
                >
                    {i18n._(lifecycleLabels[server.lifecycle])}
                </Badge>
            )}
            {server.suspendedAt && (
                <Badge variant='warning'>
                    <Trans>Suspended</Trans>
                </Badge>
            )}
        </span>
    )
}

export default ServerStatus
