import {
    ConsolePicker,
    consoleLink,
    useConsoleLauncher,
} from '@/features/servers/components/client/Overview/ConsolePicker.tsx'
import PhoneActions, {
    type PhoneAction,
    phoneMenuClass,
    powerPhoneActions,
} from '@/features/servers/components/client/Overview/PhoneActions.tsx'
import PowerButtons, {
    KillMenuItem,
    type PowerAction,
} from '@/features/servers/components/client/Overview/PowerButtons.tsx'
import RenameServerDialog from '@/features/servers/components/client/Overview/RenameServerDialog.tsx'
import AddressChangeNotice from '@/features/servers/components/notices/AddressChangeNotice.tsx'
import { useAfterRestart } from '@/features/servers/components/notices/RestartButton.tsx'
import ServerNoticeLines from '@/features/servers/components/notices/ServerNoticeLines.tsx'
import PowerActionToast from '@/features/servers/components/power/PowerActionToast.tsx'
import usePowerActions from '@/features/servers/components/power/use-power-actions.ts'
import {
    sendPowerCommand,
    useServer,
    useServerState,
} from '@/features/servers/detail/api.ts'
import { mustStayOff } from '@/features/servers/lifecycle.ts'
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

import { Button } from '@/components/ui/Button'
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/DropdownMenu'
import { PageToolbar } from '@/components/ui/PageToolbar'

const permissions: Record<PowerAction, App.Enums.Server.ServerPermission> = {
    start: 'power.start',
    resume: 'power.start',
    restart: 'power.restart',
    shutdown: 'power.stop',
    kill: 'power.kill',
    reset: 'power.kill',
}

/**
 * The overview's actions, on the row under the heading: Open console (the
 * page's one primary, until the server is off and Start is), Restart and Shut down, and
 * a ⋯ menu with Rename, the other ways into the console and Force off. A phone
 * has the first three as large buttons. Anything the account may not do on this
 * server is left out rather than disabled.
 */
const Toolbar = () => {
    const { t } = useLingui()
    const { data: server, refetch } = useServer()
    const { data: state, isUnknown } = useServerState()
    useAfterRestart(server, state, refetch)
    const launcher = useConsoleLauncher(server)
    const [sending, setSending] = useState<PowerAction | null>(null)
    const [renaming, setRenaming] = useState(false)

    const can = (permission: App.Enums.Server.ServerPermission) =>
        !server || server.permissions.includes(permission)
    const allowed = (action: PowerAction) => can(permissions[action])

    const onAction = usePowerActions({
        name: server?.name ?? '',
        state,
        // Only once the question is answered: the buttons say what is sent.
        send: async action => {
            if (!server) return

            setSending(action)
            try {
                await sendPowerCommand(server.uuid, action)
            } finally {
                setSending(null)
            }
        },
    })

    const isUnavailable =
        !!server?.isGuestUnrecognized || !!server?.isGuestMissing
    const powerState =
        isUnknown || isUnavailable ? undefined : state?.powerState
    const isOff = powerState === 'stopped' || powerState === 'paused'
    const busy = state?.pendingPowerAction?.command ?? sending ?? undefined
    const isKeptOff = !!server && mustStayOff(server)
    const isRestartNeeded =
        (server?.pendingChanges.length ?? 0) > 0 && !isUnavailable && !isKeptOff
    const canConsole = can('console.session') && !!server
    const isConsoleDown =
        isUnavailable || (isUnknown && !!server?.isNodeUnreachable)
    const canKill = allowed('kill')
    const canRename = can('settings.rename') && !!server
    const hasMenu = canRename || canConsole || canKill
    const power = {
        powerState,
        busy,
        allowed,
        mustStayOff: isKeptOff,
        onAction,
        isRestartNeeded,
    }
    const powerButtons = <PowerButtons {...power} />

    const consoleAction: PhoneAction = {
        id: 'console',
        icon: IconTerminal2,
        label: t`Console`,
        primary: !isOff,
        disabled: !server || isConsoleDown,
        onClick: launcher.open,
    }
    const powerActions = powerPhoneActions(power)
    const phoneActions = !can('console.session')
        ? powerActions
        : isOff
          ? [...powerActions, consoleAction]
          : [consoleAction, ...powerActions]

    return (
        <>
            <PageToolbar
                actions={
                    <>
                        <PhoneActions actions={phoneActions} />
                        {isOff && powerButtons}
                        {can('console.session') && (
                            <Button
                                className={'max-sm:hidden'}
                                variant={isOff ? 'outline' : undefined}
                                disabled={!server || isConsoleDown}
                                onClick={launcher.open}
                            >
                                <IconTerminal2 />
                                <Trans>Open console</Trans>
                            </Button>
                        )}
                        {!isOff && powerButtons}
                        {hasMenu && (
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
                                            {(canConsole || canKill) && (
                                                <DropdownMenuSeparator />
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
                                    {canKill && canConsole && (
                                        <DropdownMenuSeparator />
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
                {server && (
                    <ServerNoticeLines server={server}>
                        <AddressChangeNotice server={server} />
                    </ServerNoticeLines>
                )}
            </PageToolbar>
            {server && (
                <PowerActionToast
                    uuid={server.uuid}
                    state={state}
                    canForce={canKill}
                    onForce={onAction}
                />
            )}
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
