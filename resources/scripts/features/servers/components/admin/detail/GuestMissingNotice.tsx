import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import useServerDeletion from '@/features/servers/components/admin/use-server-deletion.tsx'
import { describeServerFlag } from '@/features/servers/flag-copy.ts'
import type { Server } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { Trans } from '@lingui/react/macro'
import { Link, useNavigate } from '@tanstack/react-router'

import {
    Alert,
    AlertAction,
    AlertDescription,
    AlertTitle,
} from '@/components/ui/Alert'
import { Button } from '@/components/ui/Button'

/**
 * The server's VM is somewhere else than Convoy has the server. Restoring a
 * backup would make a second one, so only importing it is offered.
 */
const GuestElsewhereNotice = ({
    server,
    location,
}: {
    server: Server
    location: App.Data.Server.GuestLocationData
}) => {
    const canManage = useAdminPermission('servers.manage')
    const node = isolate(location.nodeName)
    const { vmid } = location
    const ownNode = isolate(server.node?.displayName ?? '')
    const ownVmid = server.vmid

    return (
        <Alert variant={'destructive'}>
            <AlertTitle>
                <Trans>
                    This server's VM is on {node}, VMID {vmid}
                </Trans>
            </AlertTitle>
            <AlertDescription>
                <Trans>
                    Convoy has the server on {ownNode}, VMID {ownVmid}. Import
                    the VM, then delete this server with "Keep the VM on
                    Proxmox" ticked.
                </Trans>
            </AlertDescription>
            {canManage && (
                <AlertAction>
                    <Button variant={'outline'} size={'sm'} asChild>
                        <Link
                            to={'/admin/servers/import'}
                            search={{ guest: `${location.nodeId}:${vmid}` }}
                        >
                            <Trans>Import</Trans>
                        </Link>
                    </Button>
                </AlertAction>
            )}
        </Alert>
    )
}

/**
 * The server's node answers, but its VM isn't there: the node was reinstalled,
 * or somebody deleted the VM in Proxmox. The two ways on are right here,
 * because nothing else on the page works until one of them is taken.
 */
const GuestMissingNotice = ({ server }: { server: Server }) => {
    const navigate = useNavigate()
    const deletion = useServerDeletion({
        onDeleted: () => void navigate({ to: '/admin/servers' }),
    })

    if (server.guestLocation) {
        return (
            <GuestElsewhereNotice
                server={server}
                location={server.guestLocation}
            />
        )
    }

    return (
        <Alert variant={'destructive'}>
            <AlertTitle>
                <Trans>This server's VM is gone</Trans>
            </AlertTitle>
            <AlertDescription>
                {describeServerFlag('guest_missing', server.flagProperties)}
            </AlertDescription>
            <AlertAction>
                <Button variant={'outline'} size={'sm'} asChild>
                    <Link
                        to={'/servers/$serverUuid/backups'}
                        params={{ serverUuid: server.uuid }}
                    >
                        <Trans>Restore a backup</Trans>
                    </Link>
                </Button>
                <Button
                    variant={'outline'}
                    size={'sm'}
                    onClick={() => deletion.requestDelete(server)}
                >
                    <Trans>Delete server</Trans>
                </Button>
            </AlertAction>
            {deletion.dialog}
        </Alert>
    )
}

export default GuestMissingNotice
