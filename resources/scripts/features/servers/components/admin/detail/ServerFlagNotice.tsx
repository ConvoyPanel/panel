import { serverDeploymentQuery } from '@/features/servers/admin/api.ts'
import ApplySettingsButton from '@/features/servers/components/admin/detail/ApplySettingsButton.tsx'
import { describeServerFlag } from '@/features/servers/flag-copy.ts'
import { DeploymentStatus } from '@/features/servers/types'
import type { Server } from '@/types/server.ts'
import { Trans } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { Link } from '@tanstack/react-router'

import {
    Alert,
    AlertAction,
    AlertDescription,
    AlertTitle,
} from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'

/** Flags that are resolved on the page of the node the server is on now. */
const bridgeFlags = ['missing_bridge', 'unreachable_addresses']

/**
 * Why a server is flagged and what to do about it. A restore whose settings
 * weren't applied is told by its failed deployment instead, while that shows.
 */
const ServerFlagNotice = ({ server }: { server: Server }) => {
    const isRestore = server.flagReason === 'restore_incomplete'
    const { data: deployment } = useQuery({
        ...serverDeploymentQuery(server.uuid, server.lifecycle),
        enabled: isRestore,
    })

    if (!server.flagReason) return null
    if (isRestore && deployment?.status === DeploymentStatus.Failed) return null

    return (
        <Alert variant={'warning'}>
            <AlertTitle>
                <Trans>Flagged</Trans>
            </AlertTitle>
            <AlertDescription>
                {describeServerFlag(server.flagReason, server.flagProperties)}
            </AlertDescription>
            {isRestore && (
                <AlertAction>
                    <ApplySettingsButton uuid={server.uuid} />
                </AlertAction>
            )}
            {bridgeFlags.includes(server.flagReason) && (
                <AlertAction>
                    <Button variant={'outline'} size={'sm'} asChild>
                        <Link
                            to={'/admin/nodes/$nodeId/network'}
                            params={{ nodeId: String(server.nodeId) }}
                        >
                            <Trans>Open network</Trans>
                        </Link>
                    </Button>
                </AlertAction>
            )}
        </Alert>
    )
}

export default ServerFlagNotice
