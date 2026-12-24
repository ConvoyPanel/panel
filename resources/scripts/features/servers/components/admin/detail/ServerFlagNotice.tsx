import {
    serverDeploymentQuery,
    useConfirmGuest,
} from '@/features/servers/admin/api.ts'
import ApplySettingsButton from '@/features/servers/components/admin/detail/ApplySettingsButton.tsx'
import { describeServerFlag } from '@/features/servers/flag-copy.ts'
import { DeploymentStatus } from '@/features/servers/types'
import type { Server } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { Link } from '@tanstack/react-router'

import {
    Alert,
    AlertAction,
    AlertDescription,
    AlertTitle,
} from '@/components/ui/Alert'
import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'

/** Flags that are resolved on the page of the node the server is on now. */
const bridgeFlags = ['missing_bridge', 'unreachable_addresses']

/** Settles whose VM it is, for a server whose VM Convoy didn't recognize. */
const ConfirmGuestButton = ({ server }: { server: Server }) => {
    const { t } = useLingui()
    const confirm = useConfirmationStore(state => state.confirm)
    const guest = useConfirmGuest()

    const confirmGuest = () => {
        const { vmid } = server
        const name = isolate(server.name)

        void confirm({
            title: t`Is VM ${vmid} ${name}'s?`,
            description: t`Convoy will start, stop, rebuild and delete it as ${name}. Compare its disks and addresses in Proxmox first.`,
            confirmText: t`This is its VM`,
            action: () => guest.mutateAsync(server.uuid),
            actionError: t`Couldn't confirm the VM`,
            placement: 'center',
        })
    }

    return (
        <Button variant={'outline'} size={'sm'} onClick={confirmGuest}>
            <Trans>This is its VM</Trans>
        </Button>
    )
}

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
            {server.flagReason === 'identity_mismatch' && (
                <AlertAction>
                    <ConfirmGuestButton server={server} />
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
