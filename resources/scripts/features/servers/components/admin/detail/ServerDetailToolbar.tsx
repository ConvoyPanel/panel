import MigrateServerModal from '@/features/servers/components/admin/detail/MigrateServerModal.tsx'
import { canMigrate } from '@/features/servers/components/admin/detail/migration-refusal.ts'
import useServerDeletion from '@/features/servers/components/admin/use-server-deletion.tsx'
import useServerSuspension, {
    canSetSuspension,
} from '@/features/servers/components/admin/use-server-suspension.ts'
import PhoneActions, {
    phoneMenuClass,
    powerPhoneActions,
} from '@/features/servers/components/client/Overview/PhoneActions.tsx'
import PowerButtons, {
    KillMenuItem,
    type PowerAction,
    powerConfirmation,
} from '@/features/servers/components/client/Overview/PowerButtons.tsx'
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

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/DropdownMenu'
import { PageToolbar } from '@/components/ui/PageToolbar'
import { toast } from '@/components/ui/Toast'

const sentTitles: Record<PowerAction, (name: string) => string> = {
    start: name => t`Starting ${name}`,
    restart: name => t`Restarting ${name}`,
    shutdown: name => t`Shutting down ${name}`,
    kill: name => t`Stopping ${name}`,
}

interface Props {
    server: Server
    state: ServerStateData | undefined
    /** The state could not be read, which disables the power buttons. */
    unknown: boolean
}

/**
 * The admin overview's actions, under the heading: Migrate, Restart and Shut
 * down (Start once stopped), and a ⋯ menu with Force off, Suspend
 * (Unsuspend once suspended) and Delete. On a phone Restart, Shut down and
 * Suspend are large buttons, and Migrate is in the ⋯ menu.
 */
const ServerDetailToolbar = ({ server, state, unknown }: Props) => {
    const confirm = useConfirmationStore(store => store.confirm)
    const power = useSendPowerCommand(server.uuid)
    const suspension = useServerSuspension()
    const [isMigrating, setMigrating] = useState(false)
    const name = isolate(server.name)
    const navigate = useNavigate()
    const deletion = useServerDeletion({
        // The server is gone or going; the list shows which.
        onDeleted: () => navigate({ to: '/admin/servers' }),
    })

    const onAction = async (action: PowerAction) => {
        if (action === 'start') {
            try {
                await power.mutateAsync(action)
            } catch (e) {
                toast.add({
                    title: t`Power action failed`,
                    description: getApiErrorReason(e),
                    type: 'error',
                })

                return
            }
        } else if (
            !(await confirm({
                ...powerConfirmation(action, server.name),
                action: () => power.mutateAsync(action),
                actionError: t`Power action failed`,
            }))
        ) {
            return
        }

        toast.add({ title: sentTitles[action](name), type: 'success' })
    }

    const suspended = !!server.suspendedAt
    const powerState = unknown ? undefined : state?.powerState
    const busy =
        state?.pendingPowerAction?.command ??
        (power.isPending ? power.variables : undefined)
    const buttons = { powerState, busy, allowed: () => true, onAction }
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
                                { id: 'suspend', ...suspend },
                            ]}
                        />
                        <span className={'contents max-sm:hidden'}>
                            <MigrateServerModal server={server} />
                        </span>
                        <PowerButtons {...buttons} />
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
                                <DropdownMenuItem
                                    className={'sm:hidden'}
                                    disabled={!canMigrate(server)}
                                    onClick={() => setMigrating(true)}
                                >
                                    <IconArrowRight />
                                    <Trans>Migrate</Trans>
                                </DropdownMenuItem>
                                <KillMenuItem
                                    powerState={powerState}
                                    busy={busy}
                                    onAction={onAction}
                                />
                                <DropdownMenuSeparator />
                                <DropdownMenuItem
                                    className={'max-sm:hidden'}
                                    variant={
                                        suspended ? 'default' : 'destructive'
                                    }
                                    disabled={suspend.disabled}
                                    onClick={suspend.onClick}
                                >
                                    <suspend.icon />
                                    {suspend.label}
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    variant={'destructive'}
                                    disabled={
                                        server.lifecycle ===
                                            ServerLifecycle.Deleting ||
                                        server.lifecycle ===
                                            ServerLifecycle.Migrating
                                    }
                                    onClick={() =>
                                        deletion.requestDelete(server)
                                    }
                                >
                                    <IconTrash />
                                    <Trans>Delete</Trans>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </>
                }
            />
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

export default ServerDetailToolbar
