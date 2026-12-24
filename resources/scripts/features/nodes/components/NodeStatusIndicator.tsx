import { connectionErrorCopy } from '@/features/nodes/connection-errors.ts'
import { Node } from '@/types/node.ts'
import { cn } from '@/utils'
import type { MessageDescriptor } from '@lingui/core'
import { msg, t } from '@lingui/core/macro'
import { useLingui } from '@lingui/react/macro'

import { formatSince } from '@/lib/dates.ts'
import { mapConnectionErrorType } from '@/lib/transformers/node.ts'

import { StatusDot, type StatusTone } from '@/components/ui/Status'
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/Tooltip'

type Subject = Pick<Node, 'status' | 'statusCheckedAt'> & {
    statusCode: string | null
}

/**
 * A node's reachability, as of the last time `nodes:poll` checked: live
 * state, so the same dot as a server's power state. Unreachable colors its
 * label too, since someone has to act on it (Nodes board).
 */
const TONE: Record<Node['status'], StatusTone> = {
    online: 'success',
    unreachable: 'danger',
    unknown: 'unknown',
}

const LABEL: Record<Node['status'], MessageDescriptor> = {
    online: msg`Online`,
    unreachable: msg`Unreachable`,
    unknown: msg`Unknown`,
}

/**
 * Why the node reads the way it does — the whole point of the indicator, since
 * "unreachable" alone is the same unhelpful sentence the old status banner had.
 *
 * `unknown` is about Convoy, not the node: it means nothing has polled recently,
 * which on a healthy install means the scheduler or the queue worker has
 * stopped. Saying so beats implying the node is at fault.
 */
const reasonFor = (node: Subject): string => {
    if (node.status === 'online') {
        return t`Convoy reached this node’s API on its last check.`
    }

    if (node.status === 'unknown') {
        return t`Convoy checks every node each minute, but hasn’t checked this one lately. Its background jobs may have stopped.`
    }

    return connectionErrorCopy(mapConnectionErrorType(node.statusCode ?? ''))
        .title
}

/** The status as the dot alone, for a phone's top bar. */
export const NodeStatusDot = ({ node }: { node: Pick<Node, 'status'> }) => {
    const { i18n } = useLingui()

    return (
        <StatusDot tone={TONE[node.status]}>
            <span className={'sr-only'}>{i18n._(LABEL[node.status])}</span>
        </StatusDot>
    )
}

interface Props {
    node: Subject
    /** The time under the status, for a column of a table. */
    stacked?: boolean
}

const NodeStatusIndicator = ({ node, stacked = false }: Props) => {
    const { i18n, t } = useLingui()
    // How old the last answer is, once it no longer counts.
    const checked =
        node.status === 'unknown' && node.statusCheckedAt
            ? formatSince(new Date(node.statusCheckedAt))
            : null

    // Provider lives here rather than at the app root, matching StorageUsageCard:
    // there is no global one to rely on.
    return (
        <TooltipProvider>
            <Tooltip>
                <TooltipTrigger className='flex cursor-default items-center'>
                    <span
                        className={cn(
                            'inline-flex',
                            stacked ? 'flex-col' : 'items-center gap-1.5'
                        )}
                    >
                        <StatusDot
                            tone={TONE[node.status]}
                            strong={node.status === 'unreachable'}
                        >
                            {i18n._(LABEL[node.status])}
                        </StatusDot>
                        {checked && (
                            <span
                                className={cn(
                                    'text-hint text-faint whitespace-nowrap',
                                    stacked && 'pl-3.5'
                                )}
                            >
                                {t`since ${checked}`}
                            </span>
                        )}
                    </span>
                </TooltipTrigger>
                <TooltipContent className='max-w-64'>
                    {reasonFor(node)}
                </TooltipContent>
            </Tooltip>
        </TooltipProvider>
    )
}

export default NodeStatusIndicator
