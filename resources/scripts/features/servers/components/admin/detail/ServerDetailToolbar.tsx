import Can from '@/features/auth/components/Can.tsx'
import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import { useServer } from '@/features/servers/admin/api.ts'
import { useLeaveMigrationQueue } from '@/features/servers/admin/migration.ts'
import MigrateServerModal from '@/features/servers/components/admin/detail/MigrateServerModal.tsx'
import ResumeMigrationButton from '@/features/servers/components/admin/detail/ResumeMigrationButton.tsx'
import ServerFlagNotice from '@/features/servers/components/admin/detail/ServerFlagNotice.tsx'
import SuspendedNotice from '@/features/servers/components/admin/detail/SuspendedNotice.tsx'
import { canMigrate } from '@/features/servers/components/admin/detail/migration-refusal.ts'
import useServerDeletion from '@/features/servers/components/admin/use-server-deletion.tsx'
import useServerSuspension, {
    canSetSuspension,
} from '@/features/servers/components/admin/use-server-suspension.tsx'
import PhoneActions, {
    phoneMenuClass,
    powerPhoneActions,
} from '@/features/servers/components/client/Overview/PhoneActions.tsx'
import PowerButtons, {
    KillMenuItem,
    type PowerAction,
} from '@/features/servers/components/client/Overview/PowerButtons.tsx'
import { useAfterRestart } from '@/features/servers/components/notices/RestartButton.tsx'
import ServerNoticeLines from '@/features/servers/components/notices/ServerNoticeLines.tsx'
import PowerActionToast from '@/features/servers/components/power/PowerActionToast.tsx'
import usePowerActions from '@/features/servers/components/power/use-power-actions.ts'
import { describePendingNetwork } from '@/features/servers/flag-copy.ts'
import { allowsPower, canDelete } from '@/features/servers/lifecycle.ts'
import {
    type ServerStateData,
    useSendPowerCommand,
} from '@/features/servers/state/api.ts'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import {
    IconArrowRight,
    IconDots,
    IconLock,
    IconLockOpen,
    IconTrash,
} from '@tabler/icons-react'
import { useNavigate } from '@tanstack/react-router'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/DropdownMenu'
import { NoticeLine } from '@/components/ui/Notice'
import { PageToolbar } from '@/components/ui/PageToolbar'
import { toast } from '@/components/ui/Toast'

interface Props {
    server: Server
    state: ServerStateData | undefined
    /** The state could not be read, which disables the power buttons. */
    unknown: boolean
}

/**
 * The admin overview's actions, under the heading: Migrate, Restart and Shut
 * down (Start once stopped), and a ⋯ menu with Force off, Suspend and Delete.
 * What needs a look is on the left, with Unsuspend for a suspended server. On a
 * phone Restart, Shut down and Suspend (Unsuspend once suspended) are large
 * buttons, and Migrate is in the ⋯ menu.
 */
const ServerDetailToolbar = ({ server, state, unknown }: Props) => {
    const power = useSendPowerCommand(server.uuid)
    const suspension = useServerSuspension()
    const [isMigrating, setMigrating] = useState(false)
    const { refetch } = useServer(server.id)
    useAfterRestart(server, state, refetch)
    const navigate = useNavigate()
    const deletion = useServerDeletion({
        // The server is gone or going; the list shows which.
        onDeleted: () => navigate({ to: '/admin/servers' }),
    })

    const onAction = usePowerActions({
        name: server.name,
        state,
        send: action => power.mutateAsync(action),
    })

    const canPower = useAdminPermission('servers.power')
    const canManage = useAdminPermission('servers.manage')

    const suspended = !!server.suspendedAt
    const powerState = unknown ? undefined : state?.powerState
    const busy =
        state?.pendingPowerAction?.command ??
        (power.isPending ? power.variables : undefined)
    const buttons = {
        powerState,
        busy,
        allowed: (action: PowerAction) =>
            canPower && allowsPower(server, action),
        onAction,
        isRestartNeeded:
            server.pendingChanges.length > 0 &&
            !server.isGuestMissing &&
            !server.isGuestUnrecognized,
    }
    const suspend = {
        icon: suspended ? IconLockOpen : IconLock,
        label: suspended ? t`Unsuspend` : t`Suspend`,
        disabled: suspension.isPending || !canSetSuspension(server),
        onClick: () => suspension.toggle(server),
    }

    return (
        <>
            <PageToolbar
                actions={
                    <>
                        <PhoneActions
                            actions={[
                                // A suspended server is off until it's lifted.
                                ...(suspended
                                    ? []
                                    : powerPhoneActions(buttons)),
                                ...(canManage
                                    ? [{ id: 'suspend', ...suspend }]
                                    : []),
                            ]}
                        />
                        <Can permission='servers.manage'>
                            <span className={'contents max-sm:hidden'}>
                                <MigrateServerModal server={server} />
                            </span>
                        </Can>
                        <PowerButtons {...buttons} />
                        <Can permission={['servers.power', 'servers.manage']}>
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button
                                        variant={'ghost'}
                                        size={'icon'}
                                        className={phoneMenuClass}
                                        aria-label={t`More actions`}
                                    >
                                        <IconDots />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    align={'end'}
                                    className={'w-48'}
                                >
                                    <Can permission='servers.manage'>
                                        <DropdownMenuItem
                                            className={'sm:hidden'}
                                            disabled={!canMigrate(server)}
                                            onClick={() => setMigrating(true)}
                                        >
                                            <IconArrowRight />
                                            <Trans>Migrate</Trans>
                                        </DropdownMenuItem>
                                    </Can>
                                    <Can permission='servers.power'>
                                        <KillMenuItem
                                            powerState={
                                                buttons.allowed('kill')
                                                    ? powerState
                                                    : undefined
                                            }
                                            busy={busy}
                                            onAction={onAction}
                                        />
                                    </Can>
                                    {canManage && (
                                        <>
                                            {canPower && (
                                                <DropdownMenuSeparator />
                                            )}
                                            {!suspended && (
                                                <DropdownMenuItem
                                                    className={'max-sm:hidden'}
                                                    variant={'destructive'}
                                                    disabled={suspend.disabled}
                                                    onClick={suspend.onClick}
                                                >
                                                    <IconLock />
                                                    {suspend.label}
                                                </DropdownMenuItem>
                                            )}
                                            <DropdownMenuItem
                                                variant={'destructive'}
                                                disabled={
                                                    !canDelete(server.lifecycle)
                                                }
                                                onClick={() =>
                                                    deletion.requestDelete(
                                                        server
                                                    )
                                                }
                                            >
                                                <IconTrash />
                                                <Trans>Delete</Trans>
                                            </DropdownMenuItem>
                                        </>
                                    )}
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </Can>
                    </>
                }
            >
                <ServerNoticeLines server={server} isAdmin>
                    <SuspendedNotice server={server} />
                    {!server.isGuestMissing && (
                        <ServerFlagNotice server={server} />
                    )}
                    {/* Until then `DeploymentFailureNotice` says it. */}
                    {server.isNetworkPending &&
                        server.lifecycle === ServerLifecycle.Ready && (
                            <NoticeLine
                                action={
                                    <ResumeMigrationButton uuid={server.uuid} />
                                }
                            >
                                {describePendingNetwork(server)}
                            </NoticeLine>
                        )}
                    {server.waitsToMoveTo && (
                        <WaitingToMove
                            server={server}
                            to={server.waitsToMoveTo}
                        />
                    )}
                </ServerNoticeLines>
            </PageToolbar>
            <PowerActionToast
                uuid={server.uuid}
                state={state}
                canForce={canPower}
                onForce={onAction}
            />
            {suspension.dialog}
            {/* From the phone's menu, which unmounts before it opens. */}
            <MigrateServerModal
                server={server}
                open={isMigrating}
                onOpenChange={setMigrating}
            />
            {deletion.dialog}
        </>
    )
}

/** One of several servers that move one after another, before its turn. */
const WaitingToMove = ({ server, to }: { server: Server; to: string }) => {
    const leave = useLeaveMigrationQueue()
    const node = isolate(to)

    return (
        <NoticeLine
            action={
                <Can permission='servers.manage'>
                    <Button
                        variant={'outline'}
                        size={'sm'}
                        loading={leave.isPending}
                        onClick={() =>
                            leave.mutate(server.uuid, {
                                onError: error =>
                                    toast.add({
                                        title: t`Couldn’t cancel the move`,
                                        description: getApiErrorReason(error),
                                        type: 'error',
                                    }),
                            })
                        }
                    >
                        <Trans>Cancel move</Trans>
                    </Button>
                </Can>
            }
        >
            <Trans>Waiting for its turn to move to {node}.</Trans>
        </NoticeLine>
    )
}

export default ServerDetailToolbar
