import type { PowerButtonsProps } from '@/features/servers/components/client/Overview/PowerButtons.tsx'
import { t } from '@lingui/core/macro'
import {
    IconPlayerPlay,
    IconPower,
    IconRotateClockwise,
} from '@tabler/icons-react'

import { TablerIcon } from '@/lib/tabler.ts'

import { Button } from '@/components/ui/Button'
import { NoticeDot } from '@/components/ui/Notice'

export interface PhoneAction {
    id: string
    icon: TablerIcon
    label: string
    /** The page's one filled button. */
    primary?: boolean
    disabled?: boolean
    /** In flight: a spinner takes the icon's place. */
    loading?: boolean
    /** The page has a notice about it. */
    hasNotice?: boolean
    onClick: () => void
}

/** For the ⋯ button beside them, which is a phone's size there. */
export const phoneMenuClass = 'max-sm:h-14 max-sm:w-10 max-sm:[&_svg]:size-5!'

/** What `PowerButtons` offers from `sm` up, as a phone's large buttons. */
export const powerPhoneActions = ({
    powerState,
    busy,
    allowed,
    mustStayOff = false,
    onAction,
    isRestartNeeded = false,
}: PowerButtonsProps): PhoneAction[] => {
    const isPaused = powerState === 'paused'
    const actions = (
        powerState === 'stopped' || isPaused
            ? [
                  {
                      id: isPaused ? 'resume' : 'start',
                      icon: IconPlayerPlay,
                      label: isPaused
                          ? t({ message: 'Resume', context: 'power action' })
                          : t`Start`,
                      primary: true,
                  },
              ]
            : [
                  {
                      id: 'restart',
                      icon: IconRotateClockwise,
                      label: t`Restart`,
                      hasNotice: isRestartNeeded,
                  },
                  { id: 'shutdown', icon: IconPower, label: t`Shut down` },
              ]
    ) as (Omit<PhoneAction, 'id' | 'onClick'> & {
        id: 'start' | 'resume' | 'restart' | 'shutdown'
    })[]

    return actions
        .filter(({ id }) => allowed(id))
        .map(action => ({
            ...action,
            loading:
                busy === action.id ||
                (action.id === 'restart' && busy === 'reset'),
            disabled:
                powerState === undefined ||
                (action.id !== 'shutdown' && mustStayOff) ||
                !!busy,
            onClick: () => onAction(action.id),
        }))
}

/**
 * A server's main actions on a phone, as large buttons of one width in the
 * page's `PageToolbar`, which gives them the whole row. The ⋯ menu comes after
 * them, for what's left.
 */
const PhoneActions = ({ actions }: { actions: PhoneAction[] }) =>
    actions.length > 0 && (
        <div
            data-slot={'phone-actions'}
            className={'flex min-w-0 flex-1 gap-2 sm:hidden'}
        >
            {actions.map(
                ({ id, icon: Icon, label, primary, hasNotice, ...button }) => (
                    <Button
                        key={id}
                        variant={primary ? 'default' : 'outline'}
                        icon={<Icon className={'size-5'} stroke={1.75} />}
                        className={
                            'text-hint h-auto min-h-14 min-w-0 flex-1 basis-0 flex-col gap-1 px-1 py-2 leading-4 whitespace-normal data-icon-start:pl-1 [&_svg]:size-5!'
                        }
                        {...button}
                    >
                        <span
                            className={
                                'max-w-full text-center wrap-break-word hyphens-auto'
                            }
                        >
                            {hasNotice && (
                                <NoticeDot
                                    className={
                                        'me-1.5 inline-block align-[1px]'
                                    }
                                />
                            )}
                            {label}
                        </span>
                    </Button>
                )
            )}
        </div>
    )

export default PhoneActions
