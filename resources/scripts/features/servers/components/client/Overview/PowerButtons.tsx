import { isolate } from '@/utils/bidi.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconPlayerStop } from '@tabler/icons-react'

import type { ConfirmOptions } from '@/components/ui/AlertDialog/ConfirmDialog.types.ts'
import { Button } from '@/components/ui/Button'
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'

export type PowerAction = 'start' | 'restart' | 'shutdown' | 'kill'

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
            }
    }
}

export interface PowerButtonsProps {
    /** `running` or `stopped`; undefined while unknown, which disables both. */
    powerState: string | undefined
    /** The action in flight, from the live state or a request being sent. */
    busy: string | undefined
    allowed: (action: PowerAction) => boolean
    onAction: (action: PowerAction) => void
}

/**
 * Restart and Shut down while the server runs, Start in their place once it
 * has stopped, as the page's primary. The button for the action in flight says
 * so (Restart becomes Restarting) and the rest wait until it clears. Force off is not here: it goes in
 * the page's ⋯ menu as `KillMenuItem`.
 *
 * From `sm` up. A phone has the same as large buttons (`PhoneActions`).
 */
const PowerButtons = ({
    powerState,
    busy,
    allowed,
    onAction,
}: PowerButtonsProps) => {
    if (powerState === 'stopped') {
        return allowed('start') ? (
            <Button
                className={'max-sm:hidden'}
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
                    className={'max-sm:hidden'}
                    holdWidth={false}
                    loading={busy === 'restart'}
                    pendingLabel={t`Restarting`}
                    disabled={disabled}
                    onClick={() => onAction('restart')}
                >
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

export const KillMenuItem = ({
    powerState,
    busy,
    onAction,
}: Pick<PowerButtonsProps, 'powerState' | 'busy' | 'onAction'>) => (
    <DropdownMenuItem
        variant={'destructive'}
        disabled={powerState !== 'running' || !!busy}
        onClick={() => onAction('kill')}
    >
        <IconPlayerStop />
        <Trans>Force off</Trans>
    </DropdownMenuItem>
)

export default PowerButtons
