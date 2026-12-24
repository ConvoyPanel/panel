import BandwidthBadge from '@/features/bandwidth/components/BandwidthBadge.tsx'
import { isUnavailable, lifecycleLabels } from '@/features/servers/lifecycle.ts'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { Trans, useLingui } from '@lingui/react/macro'

import { Badge } from '@/components/ui/Badge'

import PowerStateBadge from './PowerStateBadge.tsx'

interface Props {
    server: Pick<
        Server,
        | 'suspendedAt'
        | 'powerState'
        | 'isNodeUnreachable'
        | 'isGuestUnrecognized'
    > & {
        lifecycle: `${ServerLifecycle}`
        waitsToMoveTo?: string | null
        bandwidth: Pick<Server['bandwidth'], 'usage' | 'limit'>
    }
}

/**
 * What the server is doing, in one place: running or stopped, or the stage,
 * the suspension, the silent node or the VM that isn't its own, which say more
 * than its power does. Conditions are pills: a failure in red, work in progress
 * in blue, and in amber a suspension, a server that is unavailable, an
 * unreachable node or bandwidth that is running out.
 */
const ServerStatus = ({ server }: Props) => {
    const { i18n } = useLingui()
    const { lifecycle, suspendedAt, isNodeUnreachable, bandwidth } = server
    const isReady = lifecycle === ServerLifecycle.Ready
    const isReplaced = isUnavailable(server)

    return (
        <span className='flex flex-wrap items-center gap-x-2 gap-y-1'>
            {isReady && !suspendedAt && !isNodeUnreachable && !isReplaced && (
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
            {isReplaced && (
                <Badge variant='warning'>
                    <Trans>Unavailable</Trans>
                </Badge>
            )}
            {isNodeUnreachable && !suspendedAt && !isReplaced && (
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
