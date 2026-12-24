import { isWaitingCommand } from '@/features/servers/power-state.ts'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { msg, t } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import {
    IconPlayerStop,
    IconPower,
    IconRotateClockwise,
} from '@tabler/icons-react'

import type { ConfirmOptions } from '@/components/ui/AlertDialog/ConfirmDialog.types.ts'
import { Button } from '@/components/ui/Button'
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'
import { NoticeDot } from '@/components/ui/Notice'

/** `reset` is Force restart, and is only offered while a restart waits. */
export type PowerAction = 'start' | 'restart' | 'shutdown' | 'kill' | 'reset'

/** The confirmation for each action, naming the server. Starting one needs none. */
export const powerConfirmation = (
    action: Exclude<PowerAction, 'start'>,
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

interface Props {
    /** `running` or `stopped`; undefined while unknown, which disables both. */
    powerState: string | undefined
    /** The action in flight, from the live state or a request being sent. */
    busy: string | undefined
    allowed: (action: PowerAction) => boolean
    onAction: (action: PowerAction) => void
    /**
     * Something waits for a restart: Restart has the notice's dot, and stays a
     * button on a phone.
     */
    isRestartNeeded?: boolean
}

/**
 * Restart and Shut down while the server runs, Start in their place once it
 * has stopped, as the page's primary. The button for the action in flight says
 * so (Restart becomes Restarting) and the rest wait until it clears. Force off is not here: it goes in
 * the page's ⋯ menu as `KillMenuItem`.
 *
 * Below `sm` Restart and Shut down move into the ⋯ menu (`PowerMenuItems`) so
 * the toolbar fits on one row; Start stays a button.
 */
const PowerButtons = ({
    powerState,
    busy,
    allowed,
    onAction,
    isRestartNeeded = false,
}: Props) => {
    if (powerState === 'stopped') {
        return allowed('start') ? (
            <Button
                holdWidth={false}
                loading={busy === 'start'}
                pendingLabel={t`Starting`}
                disabled={!!busy}
                onClick={() => onAction('start')}
            >
                <Trans>Start</Trans>
            </Button>
        ) : null
    }

    const disabled = powerState !== 'running' || !!busy

    return (
        <>
            {allowed('restart') && (
                <Button
                    variant={'outline'}
                    className={cn(!isRestartNeeded && 'max-sm:hidden')}
                    holdWidth={false}
                    loading={busy === 'restart' || busy === 'reset'}
                    pendingLabel={t`Restarting`}
                    disabled={disabled}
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

/** The actions `PowerMenuItems` shows on a phone: none once stopped. */
export const phonePowerActions = (
    powerState: string | undefined,
    allowed: (action: PowerAction) => boolean
): ('restart' | 'shutdown')[] =>
    powerState === 'stopped'
        ? []
        : (['restart', 'shutdown'] as const).filter(allowed)

const menuItems = {
    restart: {
        icon: IconRotateClockwise,
        label: msg`Restart`,
        pending: msg`Restarting…`,
    },
    shutdown: {
        icon: IconPower,
        label: msg`Shut down`,
        pending: msg`Shutting down…`,
    },
} as const

/**
 * Restart and Shut down as ⋯ menu items, shown only below `sm`, where
 * `PowerButtons` hides them. The page puts `sm:hidden` separators round them.
 */
export const PowerMenuItems = ({
    powerState,
    busy,
    allowed,
    onAction,
    isRestartNeeded = false,
}: Props) => {
    const { i18n } = useLingui()
    const actions = phonePowerActions(powerState, allowed).filter(
        action => !(isRestartNeeded && action === 'restart')
    )

    return actions.map(action => {
        const { icon: Icon, label, pending } = menuItems[action]

        return (
            <DropdownMenuItem
                key={action}
                className={'sm:hidden'}
                disabled={powerState !== 'running' || !!busy}
                onClick={() => onAction(action)}
            >
                <Icon />
                {i18n._(busy === action ? pending : label)}
            </DropdownMenuItem>
        )
    })
}

/** Force off, and Force restart next to it while a restart waits for the server. */
export const KillMenuItem = ({
    powerState,
    busy,
    onAction,
}: Pick<Props, 'powerState' | 'busy' | 'onAction'>) => (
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
                powerState !== 'running' || (!!busy && !isWaitingCommand(busy))
            }
            onClick={() => onAction('kill')}
        >
            <IconPlayerStop />
            <Trans>Force off</Trans>
        </DropdownMenuItem>
    </>
)

export default PowerButtons
