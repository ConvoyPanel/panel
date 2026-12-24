import useServerDeletion from '@/features/servers/components/admin/use-server-deletion.tsx'
import { describeServerFlag } from '@/features/servers/flag-copy.ts'
import type { Server } from '@/types/server.ts'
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
 * The server's node answers, but its VM isn't there: the node was reinstalled,
 * or somebody deleted the VM in Proxmox. The two ways on are right here,
 * because nothing else on the page works until one of them is taken.
 */
const GuestMissingNotice = ({ server }: { server: Server }) => {
    const navigate = useNavigate()
    const deletion = useServerDeletion({
        onDeleted: () => void navigate({ to: '/admin/servers' }),
    })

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
