import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import useServerDeletion from '@/features/servers/components/admin/use-server-deletion.tsx'
import {
    describeServerFlag,
    nameGuestLocations,
} from '@/features/servers/flag-copy.ts'
import ImportGuestLink from '@/features/servers/import/components/ImportGuestLink.tsx'
import type { Server } from '@/types/server.ts'
import { plural } from '@lingui/core/macro'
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
    const canManage = useAdminPermission('servers.manage')
    const deletion = useServerDeletion({
        onDeleted: () => void navigate({ to: '/admin/servers' }),
    })
    const guests = server.guestLocations
    const vms = nameGuestLocations(guests)

    return (
        <Alert variant={'destructive'}>
            <AlertTitle>
                <Trans>This server's VM is gone</Trans>
            </AlertTitle>
            <AlertDescription>
                <p>
                    {describeServerFlag('guest_missing', server.flagProperties)}
                </p>
                {guests.length > 0 && (
                    <>
                        <p>
                            {plural(guests.length, {
                                one: `${vms} has this server's UUID. Check that it's the current one before you import it.`,
                                other: `${vms} have this server's UUID. Check which one is current before you import it.`,
                            })}
                        </p>
                        <p>
                            <Trans>
                                Deleting this server deletes its backups too.
                                With "Keep the VM on Proxmox" ticked, they stay
                                on their storage, but Convoy no longer lists
                                them.
                            </Trans>
                        </p>
                    </>
                )}
            </AlertDescription>
            <AlertAction>
                {guests.length > 0 && canManage && (
                    <ImportGuestLink guests={guests} />
                )}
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
