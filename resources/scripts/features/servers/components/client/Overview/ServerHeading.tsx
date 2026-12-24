import type { PendingPowerAction } from '@/types/server'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { formatDistanceStrict, subSeconds } from 'date-fns'
import { Fragment, ReactNode } from 'react'

import Skeleton from '@/components/ui/Skeleton.tsx'
import { StatusDot } from '@/components/ui/Status'
import { Heading } from '@/components/ui/Typography'

/** What the live state endpoint says, the parts the heading reads. */
export interface HeadingState {
    powerState: string
    /** Seconds. */
    uptime: number
    pendingPowerAction?: Pick<PendingPowerAction, 'command'> | null
}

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
}

const transitions: Record<PendingPowerAction['command'], MessageDescriptor> = {
    start: msg`Starting`,
    restart: msg`Restarting`,
    shutdown: msg`Shutting down`,
    kill: msg`Stopping`,
    reset: msg`Restarting`,
    resume: msg`Starting`,
    suspend: msg`Suspending`,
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

    const pending = state.pendingPowerAction?.command

    if (pending) {
        return (
            <StatusDot tone={'warning'} strong>
                {i18n._(transitions[pending])}
            </StatusDot>
        )
    }

    return state.powerState === 'running' ? (
        <StatusDot tone={'success'} strong>
            <Trans>Running</Trans>
        </StatusDot>
    ) : (
        <StatusDot tone={'neutral'} strong>
            <Trans>Stopped</Trans>
        </StatusDot>
    )
}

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
        hostname && (
            <span key={'hostname'} className={'min-w-0 truncate'}>
                <bdi>{hostname}</bdi>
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
            <div
                className={
                    'text-muted-foreground flex min-h-5 min-w-0 flex-wrap items-center gap-x-3 gap-y-1 tabular-nums'
                }
            >
                {items.map((item, index) => (
                    <Fragment key={index}>
                        {index > 0 && (
                            <span
                                aria-hidden
                                className={
                                    'bg-placeholder size-[3px] shrink-0 rounded-full'
                                }
                            />
                        )}
                        {item}
                    </Fragment>
                ))}
            </div>
        </div>
    )
}

export default ServerHeading
