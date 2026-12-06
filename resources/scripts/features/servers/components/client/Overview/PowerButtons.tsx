import { IconPlayerStop } from '@tabler/icons-react'

import type { ConfirmOptions } from '@/components/ui/AlertDialog/ConfirmDialog.types.ts'
import { Button } from '@/components/ui/Button'
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'

export type PowerAction = 'start' | 'restart' | 'shutdown' | 'kill'

/** The confirmation for each action, naming the server. */
export const powerConfirmation = (
    action: PowerAction,
    name: string
): ConfirmOptions => {
    switch (action) {
        case 'start':
            return { title: `Start ${name}?`, confirmText: 'Start' }
        case 'restart':
            return {
                title: `Restart ${name}?`,
                description: "Anything on it that isn't saved is lost.",
                confirmText: 'Restart',
            }
        case 'shutdown':
            return {
                title: `Shut down ${name}?`,
                description: "Anything on it that isn't saved is lost.",
                confirmText: 'Shut down',
            }
        case 'kill':
            return {
                title: `Kill ${name}?`,
                description:
                    "Kill cuts the power without shutting down. Anything on it that isn't saved is lost.",
                confirmText: 'Kill',
                confirmButton: { variant: 'destructive' },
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
}

/**
 * Restart and Shut down while the server runs, Start in their place once it
 * has stopped. The button for the action in flight says so (Restart becomes
 * Restarting) and the rest wait until it clears. Kill is not here: it goes in
 * the page's ⋯ menu as `KillMenuItem`.
 */
const PowerButtons = ({ powerState, busy, allowed, onAction }: Props) => {
    if (powerState === 'stopped') {
        return allowed('start') ? (
            <Button
                variant={'outline'}
                holdWidth={false}
                loading={busy === 'start'}
                pendingLabel={'Starting'}
                disabled={!!busy}
                onClick={() => onAction('start')}
            >
                Start
            </Button>
        ) : null
    }

    const disabled = powerState !== 'running' || !!busy

    return (
        <>
            {allowed('restart') && (
                <Button
                    variant={'outline'}
                    holdWidth={false}
                    loading={busy === 'restart'}
                    pendingLabel={'Restarting'}
                    disabled={disabled}
                    onClick={() => onAction('restart')}
                >
                    Restart
                </Button>
            )}
            {allowed('shutdown') && (
                <Button
                    variant={'outline'}
                    holdWidth={false}
                    loading={busy === 'shutdown'}
                    pendingLabel={'Shutting down'}
                    disabled={disabled}
                    onClick={() => onAction('shutdown')}
                >
                    Shut down
                </Button>
            )}
        </>
    )
}

export const KillMenuItem = ({
    powerState,
    busy,
    onAction,
}: Pick<Props, 'powerState' | 'busy' | 'onAction'>) => (
    <DropdownMenuItem
        variant={'destructive'}
        disabled={powerState !== 'running' || !!busy}
        onClick={() => onAction('kill')}
    >
        <IconPlayerStop />
        Kill
    </DropdownMenuItem>
)

export default PowerButtons
