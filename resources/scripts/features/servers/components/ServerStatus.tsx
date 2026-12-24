import BandwidthBadge from '@/features/bandwidth/components/BandwidthBadge.tsx'
import { lifecycleLabels } from '@/features/servers/lifecycle.ts'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { Trans, useLingui } from '@lingui/react/macro'

import { Badge } from '@/components/ui/Badge'

import PowerStateBadge from './PowerStateBadge.tsx'

interface Props {
    server: Pick<Server, 'suspendedAt' | 'powerState' | 'isNodeUnreachable'> & {
        lifecycle: `${ServerLifecycle}`
        waitsToMoveTo?: string | null
        bandwidth: Pick<Server['bandwidth'], 'usage' | 'limit'>
    }
}

/**
 * What the server is doing, in one place: running or stopped, or the stage,
 * the suspension or the silent node that say more than its power does.
 * Conditions are pills: a failure in red, work in progress in blue, a
 * suspension, an unreachable node or bandwidth that is running out in amber.
 */
const ServerStatus = ({ server }: Props) => {
    const { i18n } = useLingui()
    const { lifecycle, suspendedAt, isNodeUnreachable, bandwidth } = server
    const isReady = lifecycle === ServerLifecycle.Ready

    return (
        <span className='flex flex-wrap items-center gap-x-2 gap-y-1'>
            {isReady && !suspendedAt && !isNodeUnreachable && (
                <PowerStateBadge
                    state={server.powerState}
                    className='text-muted-foreground'
                />
            )}
            {!isReady && (
                <Badge
                    variant={lifecycle.endsWith('_failed') ? 'danger' : 'info'}
                >
                    {i18n._(lifecycleLabels[lifecycle])}
                </Badge>
            )}
            {suspendedAt && (
                <Badge variant='warning'>
                    <Trans>Suspended</Trans>
                </Badge>
            )}
            {isNodeUnreachable && !suspendedAt && (
                <Badge variant='warning'>
                    <Trans>Node unreachable</Trans>
                </Badge>
            )}
            {server.waitsToMoveTo && (
                <Badge variant='secondary'>
                    <Trans>Waiting to move</Trans>
                </Badge>
            )}
            <BandwidthBadge usage={bandwidth.usage} limit={bandwidth.limit} />
        </span>
    )
}

export default ServerStatus
