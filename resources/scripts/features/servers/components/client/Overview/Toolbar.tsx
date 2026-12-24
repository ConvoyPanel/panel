import {
    ConsolePicker,
    consoleLink,
    useConsoleLauncher,
} from '@/features/servers/components/client/Overview/ConsolePicker.tsx'
import PowerButtons, {
    KillMenuItem,
    type PowerAction,
    PowerMenuItems,
    phonePowerActions,
    powerConfirmation,
} from '@/features/servers/components/client/Overview/PowerButtons.tsx'
import RenameServerDialog from '@/features/servers/components/client/Overview/RenameServerDialog.tsx'
import { useAfterRestart } from '@/features/servers/components/notices/RestartButton.tsx'
import ServerNoticeLines from '@/features/servers/components/notices/ServerNoticeLines.tsx'
import {
    sendPowerCommand,
    useServer,
    useServerState,
} from '@/features/servers/detail/api.ts'
import { usePowerActionToast } from '@/features/servers/detail/use-power-action-toast.ts'
import { cn } from '@/utils'
import { getApiErrorReason } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import {
    IconDots,
    IconExternalLink,
    IconPencil,
    IconSettings,
    IconTerminal2,
} from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'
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

const permissions: Record<PowerAction, App.Enums.Server.ServerPermission> = {
    start: 'power.start',
    restart: 'power.restart',
    shutdown: 'power.stop',
    kill: 'power.kill',
}

/**
 * The overview's actions, on the row under the heading: Open console (the
 * page's one primary, until the server is off and Start is), Restart and Shut down, and
 * a ⋯ menu with Rename, the other ways into the console and Force off. On a phone Restart
 * and Shut down are in the ⋯ menu too, so the row fits. Anything the account
 * may not do on this server is left out rather than disabled.
 */
const Toolbar = () => {
    const { t } = useLingui()
    // The in-progress, success and failure toast for power actions on this
    // server; dismissed when the overview unmounts.
    usePowerActionToast()

    const { data: server, refetch } = useServer()
    const { data: state, isUnknown } = useServerState()
    useAfterRestart(server, state, refetch)
    const confirm = useConfirmationStore(store => store.confirm)
    const launcher = useConsoleLauncher(server)
    const [sending, setSending] = useState<PowerAction | null>(null)
    const [renaming, setRenaming] = useState(false)

    const can = (permission: App.Enums.Server.ServerPermission) =>
        !server || server.permissions.includes(permission)
    const allowed = (action: PowerAction) => can(permissions[action])

    const onAction = async (action: PowerAction) => {
        if (!server) return

        setSending(action)
        if (action === 'start') {
            await sendPowerCommand(server.uuid, action).catch(e =>
                toast.add({
                    title: t`Power action failed`,
                    description: getApiErrorReason(e),
                    type: 'error',
                })
            )
        } else {
            await confirm({
                ...powerConfirmation(action, server.name),
                action: () => sendPowerCommand(server.uuid, action),
                actionError: t`Power action failed`,
            })
        }
        setSending(null)
    }

    const powerState = isUnknown ? undefined : state?.powerState
    const isOff = powerState === 'stopped'
    const busy = state?.pendingPowerAction?.command ?? sending ?? undefined
    const isRestartNeeded = (server?.pendingChanges.length ?? 0) > 0
    const canConsole = can('console.session') && !!server
    const isConsoleDown = isUnknown && !!server?.isNodeUnreachable
    const canKill = allowed('kill')
    const canRename = can('settings.rename') && !!server
    const phonePower = phonePowerActions(powerState, allowed).length > 0
    // Wider than a phone the menu holds only Rename, the console links and
    // Force off.
    const desktopMenu = canRename || canConsole || canKill
    const powerButtons = (
        <PowerButtons
            powerState={powerState}
            busy={busy}
            allowed={allowed}
            onAction={onAction}
            isRestartNeeded={isRestartNeeded}
        />
    )

    return (
        <>
            <PageToolbar
                actions={
                    <>
                        {isOff && powerButtons}
                        {can('console.session') && (
                            <Button
                                variant={isOff ? 'outline' : undefined}
                                disabled={!server || isConsoleDown}
                                onClick={launcher.open}
                            >
                                <IconTerminal2 />
                                <Trans>Open console</Trans>
                            </Button>
                        )}
                        {!isOff && powerButtons}
                        {(desktopMenu || phonePower) && (
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button
                                        variant={'ghost'}
                                        size={'icon'}
                                        className={cn(
                                            !desktopMenu && 'sm:hidden'
                                        )}
                                        aria-label={t`More actions`}
                                    >
                                        <IconDots />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    align={'end'}
                                    className={'min-w-56'}
                                >
                                    {canRename && (
                                        <>
                                            <DropdownMenuItem
                                                onClick={() =>
                                                    setRenaming(true)
                                                }
                                            >
                                                <IconPencil />
                                                <Trans>Rename…</Trans>
                                            </DropdownMenuItem>
                                            {(canConsole ||
                                                canKill ||
                                                phonePower) && (
                                                <DropdownMenuSeparator
                                                    className={cn(
                                                        !canConsole &&
                                                            !canKill &&
                                                            'sm:hidden'
                                                    )}
                                                />
                                            )}
                                        </>
                                    )}
                                    {canConsole && server && (
                                        <>
                                            <DropdownMenuItem
                                                asChild
                                                disabled={isConsoleDown}
                                            >
                                                <Link
                                                    {...consoleLink(
                                                        server.uuid,
                                                        launcher.lastUsed ??
                                                            'novnc'
                                                    )}
                                                    target={'_blank'}
                                                    rel={'noopener noreferrer'}
                                                    onClick={launcher.launched(
                                                        launcher.lastUsed ??
                                                            'novnc'
                                                    )}
                                                >
                                                    <IconExternalLink />
                                                    <Trans>
                                                        Open console in new
                                                        window
                                                    </Trans>
                                                </Link>
                                            </DropdownMenuItem>
                                            <DropdownMenuItem
                                                disabled={isConsoleDown}
                                                onClick={() =>
                                                    launcher.setPicking(true)
                                                }
                                            >
                                                <IconSettings />
                                                <Trans>Console options…</Trans>
                                            </DropdownMenuItem>
                                        </>
                                    )}
                                    {canConsole && phonePower && (
                                        <DropdownMenuSeparator
                                            className={'sm:hidden'}
                                        />
                                    )}
                                    <PowerMenuItems
                                        powerState={powerState}
                                        busy={busy}
                                        allowed={allowed}
                                        onAction={onAction}
                                        isRestartNeeded={isRestartNeeded}
                                    />
                                    {canKill && (canConsole || phonePower) && (
                                        <DropdownMenuSeparator
                                            className={cn(
                                                !canConsole && 'sm:hidden'
                                            )}
                                        />
                                    )}
                                    {canKill && (
                                        <KillMenuItem
                                            powerState={powerState}
                                            busy={busy}
                                            onAction={onAction}
                                        />
                                    )}
                                </DropdownMenuContent>
                            </DropdownMenu>
                        )}
                    </>
                }
            >
                {server && <ServerNoticeLines server={server} />}
            </PageToolbar>
            {server && canRename && (
                <RenameServerDialog
                    server={server}
                    open={renaming}
                    onOpenChange={setRenaming}
                />
            )}
            {server && (
                <ConsolePicker
                    server={server}
                    open={launcher.picking}
                    onOpenChange={launcher.setPicking}
                    lastUsed={launcher.lastUsed}
                    launched={launcher.launched}
                />
            )}
        </>
    )
}

export default Toolbar
