import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import useClipboard from '@/hooks/use-clipboard.ts'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { Link } from '@tanstack/react-router'

import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'

import ServerPowerActions from './ServerPowerActions.tsx'
import { canMigrate } from './detail/migration-refusal.ts'
import { canSetSuspension } from './use-server-suspension.tsx'

interface Props {
    server: Server
    /** The dialogs belong to the page: this unmounts with its menu. */
    onMigrate: (server: Server) => void
    onSuspend: (server: Server) => void
    onDelete: (server: Server) => void
}

/** A server's row menu, with what the signed-in role may do. */
const ServerRowActions = ({
    server,
    onMigrate,
    onSuspend,
    onDelete,
}: Props) => {
    const { t } = useLingui()
    const canPower = useAdminPermission('servers.power')
    const canManage = useAdminPermission('servers.manage')
    const { copy } = useClipboard({ successMessage: t`Copied the address` })
    const { address } = server

    return (
        <>
            {(canPower || canManage) && (
                <>
                    <ServerPowerActions server={server} />
                    {(address || canManage) && <DropdownMenuSeparator />}
                </>
            )}
            {address && (
                <DropdownMenuItem onClick={() => copy(address)}>
                    <Trans>Copy address</Trans>
                </DropdownMenuItem>
            )}
            {canManage && (
                <>
                    <DropdownMenuItem asChild>
                        <Link
                            to='/servers/$serverUuid'
                            params={{ serverUuid: server.uuid }}
                        >
                            <Trans>Open as customer</Trans>
                        </Link>
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        disabled={!canMigrate(server)}
                        onClick={() => onMigrate(server)}
                    >
                        <Trans>Migrate</Trans>
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant={server.suspendedAt ? 'default' : 'destructive'}
                        disabled={!canSetSuspension(server)}
                        onClick={() => onSuspend(server)}
                    >
                        {server.suspendedAt ? (
                            <Trans>Unsuspend</Trans>
                        ) : (
                            <Trans>Suspend</Trans>
                        )}
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        variant='destructive'
                        // The API refuses a server being migrated or already
                        // being deleted. One whose deletion failed can be
                        // deleted again.
                        disabled={
                            server.lifecycle === ServerLifecycle.Deleting ||
                            server.lifecycle === ServerLifecycle.Migrating
                        }
                        onClick={() => onDelete(server)}
                    >
                        <Trans>Delete</Trans>
                    </DropdownMenuItem>
                </>
            )}
        </>
    )
}

export default ServerRowActions
