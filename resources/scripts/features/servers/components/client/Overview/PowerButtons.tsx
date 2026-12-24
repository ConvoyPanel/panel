import { isWaitingCommand } from '@/features/servers/power-state.ts'
import { isolate } from '@/utils/bidi.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconPlayerStop, IconRotateClockwise } from '@tabler/icons-react'

import type { ConfirmOptions } from '@/components/ui/AlertDialog/ConfirmDialog.types.ts'
import { Button } from '@/components/ui/Button'
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'
import { NoticeDot } from '@/components/ui/Notice'

/** `reset` is Force restart, and is only offered while a restart waits. */
export type PowerAction =
    | 'start'
    | 'resume'
    | 'restart'
    | 'shutdown'
    | 'kill'
    | 'reset'

/** The confirmation for each action, naming the server. Starting or resuming one needs none. */
export const powerConfirmation = (
    action: Exclude<PowerAction, 'start' | 'resume'>,
    name: string
): ConfirmOptions => {
    const server = isolate(name)

    switch (action) {
        case 'restart':
            return {
                title: t`Restart ${server}?`,
                description: t`Anything on it that isn't saved is lost.`,
                confirmText: t`Restart`,
            }
        case 'shutdown':
            return {
                title: t`Shut down ${server}?`,
                description: t`Anything on it that isn't saved is lost.`,
                confirmText: t`Shut down`,
            }
        case 'kill':
            return {
                title: t`Force off ${server}?`,
                description: t`This cuts the power without shutting down. Anything on it that isn't saved is lost.`,
                confirmText: t`Force off`,
                confirmButton: { variant: 'destructive' },
                placement: 'center',
            }
        case 'reset':
            return {
                title: t`Force restart ${server}?`,
                description: t`This cuts the power without shutting down. Anything on it that isn't saved is lost.`,
                confirmText: t`Force restart`,
                confirmButton: { variant: 'destructive' },
                placement: 'center',
            }
    }
}

export interface PowerButtonsProps {
    /** `running`, `stopped` or `paused`; undefined while unknown, which disables both. */
    powerState: string | undefined
    /** The action in flight, from the live state or a request being sent. */
    busy: string | undefined
    allowed: (action: PowerAction) => boolean
    /** The server can't be started for now, so Start and Restart are off. */
    mustStayOff?: boolean
    onAction: (action: PowerAction) => void
    /** Something waits for a restart: Restart has the notice's dot. */
    isRestartNeeded?: boolean
}

/**
 * Restart and Shut down while the server runs, Start in their place once it
 * has stopped, or Resume while it's paused, as the page's primary. The button
 * for the action in flight says so (Restart becomes Restarting) and the rest
 * wait until it clears. Force off is not here: it goes in the page's ⋯ menu as
 * `KillMenuItem`.
 *
 * From `sm` up. A phone has the same as large buttons (`PhoneActions`).
 */
const PowerButtons = ({
    powerState,
    busy,
    allowed,
    mustStayOff = false,
    onAction,
    isRestartNeeded = false,
}: PowerButtonsProps) => {
    if (powerState === 'stopped' || powerState === 'paused') {
        const action = powerState === 'paused' ? 'resume' : 'start'

        return allowed(action) ? (
            <Button
                className={'max-sm:hidden'}
                holdWidth={false}
                loading={busy === action}
                pendingLabel={action === 'resume' ? t`Resuming` : t`Starting`}
                disabled={!!busy || mustStayOff}
                onClick={() => onAction(action)}
            >
                {action === 'resume' ? (
                    <Trans context='power action'>Resume</Trans>
                ) : (
                    <Trans>Start</Trans>
                )}
            </Button>
        ) : null
    }

    const disabled = powerState !== 'running' || !!busy

    return (
        <>
            {allowed('restart') && (
                <Button
                    variant={'outline'}
                    className={'max-sm:hidden'}
                    holdWidth={false}
                    loading={busy === 'restart' || busy === 'reset'}
                    pendingLabel={t`Restarting`}
                    disabled={disabled || mustStayOff}
                    onClick={() => onAction('restart')}
                >
                    {isRestartNeeded && <NoticeDot />}
                    <Trans>Restart</Trans>
                </Button>
            )}
            {allowed('shutdown') && (
                <Button
                    variant={'outline'}
                    className={'max-sm:hidden'}
                    holdWidth={false}
                    loading={busy === 'shutdown'}
                    pendingLabel={t`Shutting down`}
                    disabled={disabled}
                    onClick={() => onAction('shutdown')}
                >
                    <Trans>Shut down</Trans>
                </Button>
            )}
        </>
    )
}

/** Force off, and Force restart next to it while a restart waits for the server. */
export const KillMenuItem = ({
    powerState,
    busy,
    onAction,
}: Pick<PowerButtonsProps, 'powerState' | 'busy' | 'onAction'>) => (
    <>
        {busy === 'restart' && powerState === 'running' && (
            <DropdownMenuItem
                variant={'destructive'}
                onClick={() => onAction('reset')}
            >
                <IconRotateClockwise />
                <Trans>Force restart</Trans>
            </DropdownMenuItem>
        )}
        <DropdownMenuItem
            variant={'destructive'}
            disabled={
                (powerState !== 'running' && powerState !== 'paused') ||
                (!!busy && !isWaitingCommand(busy))
            }
            onClick={() => onAction('kill')}
        >
            <IconPlayerStop />
            <Trans>Force off</Trans>
        </DropdownMenuItem>
    </>
)

export default PowerButtons
