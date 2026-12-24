import Can from '@/features/auth/components/Can.tsx'
import useServerDeletion from '@/features/servers/components/admin/use-server-deletion.tsx'
import { describeMissingGuest } from '@/features/servers/flag-copy.ts'
import ImportGuestLink from '@/features/servers/import/components/ImportGuestLink.tsx'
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
 * or somebody deleted or moved the VM in Proxmox. The ways on are right here,
 * because nothing else on the page works until one of them is taken.
 *
 * Another VM with its UUID is the server's after a move that Convoy doesn't
 * know of, or an old copy after somebody restored a backup by hand. Only the
 * admin can tell, so it's one more way on and doesn't replace the others.
 */
const GuestMissingNotice = ({ server }: { server: Server }) => {
    const navigate = useNavigate()
    const deletion = useServerDeletion({
        onDeleted: () => void navigate({ to: '/admin/servers' }),
    })
    const guests = server.guestLocations

    return (
        <Alert variant={'destructive'}>
            <AlertTitle>
                <Trans>This server's VM is gone</Trans>
            </AlertTitle>
            <AlertDescription>{describeMissingGuest(server)}</AlertDescription>
            <Can permission='servers.manage'>
                <AlertAction>
                    {guests.length > 0 && <ImportGuestLink guests={guests} />}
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
            </Can>
            {deletion.dialog}
        </Alert>
    )
}

export default GuestMissingNotice
