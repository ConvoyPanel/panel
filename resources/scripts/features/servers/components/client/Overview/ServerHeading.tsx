import {
    type HeadingState,
    describeLiveState,
} from '@/features/servers/components/live-state.ts'
import { cn } from '@/utils'
import { Trans, useLingui } from '@lingui/react/macro'
import { formatDistanceStrict, subSeconds } from 'date-fns'
import type { ReactNode } from 'react'

import Skeleton from '@/components/ui/Skeleton.tsx'
import { StatusDot } from '@/components/ui/Status'
import { Heading } from '@/components/ui/Typography'

interface Props {
    name: string | undefined
    hostname: string | undefined
    /** Undefined while the first reading loads. */
    state: HeadingState | undefined
    /** Asked and could not get a reading. */
    unknown?: boolean
    /** Leave out the live state, for a server that has no power state yet. */
    hideState?: boolean
    /** Condition pills (Installing, Suspended, Failed), after the state. */
    conditions?: ReactNode
    /**
     * On a phone, a line under the state in place of the hostname: the address
     * (`PhoneAddress`), and for staff the owner and the node.
     */
    phoneDetails?: ReactNode[]
}

const LiveState = ({
    state,
    unknown,
}: {
    state: HeadingState | undefined
    unknown?: boolean
}) => {
    const { i18n } = useLingui()

    if (unknown) {
        return (
            <StatusDot tone={'unknown'} strong>
                <Trans>Unknown</Trans>
            </StatusDot>
        )
    }

    if (!state) return <Skeleton className={'h-4 w-16'} />

    const { tone, label } = describeLiveState(state)

    return (
        <StatusDot tone={tone} strong>
            {i18n._(label)}
        </StatusDot>
    )
}

/**
 * Items on one line with a dot between them. Each brings the dot before it,
 * and the clip hides the one of whichever item starts a line, so a line that
 * wraps has no dot at either end. It stops 3px short of the text, for the
 * focus ring.
 */
const DotLine = ({
    className,
    children,
}: {
    className?: string
    children: ReactNode
}) => (
    <div
        className={cn(
            'text-muted-foreground -ml-[27px] flex min-h-5 min-w-0 flex-wrap items-center gap-y-1 tabular-nums [clip-path:inset(-4px_-4px_-4px_24px)]',
            className
        )}
    >
        {children}
    </div>
)

const DotItem = ({
    className,
    children,
}: {
    className?: string
    children: ReactNode
}) => (
    <div
        className={cn(
            'before:bg-placeholder relative flex max-w-full min-w-0 items-center pl-[27px] before:absolute before:left-3 before:size-[3px] before:rounded-full',
            className
        )}
    >
        {children}
    </div>
)

/**
 * A server's name at the resource size and its identity line under it: the
 * live state, how long it has been up, the hostname, separated by middle dots
 * (Main board). Conditions sit on the same line as pills. The page's actions
 * go in a `PageToolbar` on the next row, never beside the name.
 */
const ServerHeading = ({
    name,
    hostname,
    state,
    unknown,
    hideState = false,
    conditions,
    phoneDetails,
}: Props) => {
    const isUp =
        !unknown &&
        state?.powerState === 'running' &&
        !state.pendingPowerAction &&
        state.uptime > 0

    const uptime =
        isUp &&
        formatDistanceStrict(subSeconds(new Date(), state.uptime), new Date())

    const items = [
        !hideState && (
            <LiveState key={'state'} state={state} unknown={unknown} />
        ),
        conditions && (
            <span key={'conditions'} className={'flex items-center gap-1.5'}>
                {conditions}
            </span>
        ),
        uptime && (
            <span key={'uptime'}>
                <Trans>Uptime: {uptime}</Trans>
            </span>
        ),
    ].filter(Boolean)
    return (
        <div className={'flex min-w-0 flex-col gap-1.5'}>
            {name ? (
                <Heading size={'resource'} className={'truncate'}>
                    <bdi>{name}</bdi>
                </Heading>
            ) : (
                <Skeleton className={'my-1 h-8 w-56'} />
            )}
            <DotLine>
                {items.map((item, index) => (
                    <DotItem key={index}>{item}</DotItem>
                ))}
                {hostname && (
                    <DotItem className={cn(phoneDetails && 'max-sm:hidden')}>
                        <bdi className={'min-w-0 truncate'}>{hostname}</bdi>
                    </DotItem>
                )}
            </DotLine>
            {phoneDetails && (
                <DotLine className={'sm:hidden'}>
                    {phoneDetails.map((item, index) => (
                        <DotItem key={index}>{item}</DotItem>
                    ))}
                </DotLine>
            )}
        </div>
    )
}

export default ServerHeading
