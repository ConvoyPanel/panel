import type { AuditEntry } from '@/features/audit/api.ts'
import AuditSubjectLink from '@/features/audit/components/AuditSubjectLink.tsx'
import BatchEntries from '@/features/audit/components/BatchEntries.tsx'
import { describeAuditEvent } from '@/features/audit/event-copy.ts'
import { subjectTypeLabel } from '@/features/audit/value-labels.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react'
import { Trans as Translate } from '@lingui/react/macro'
import {
    IconKey,
    IconRobot,
    IconShieldLock,
    IconUserQuestion,
} from '@tabler/icons-react'
import {
    differenceInSeconds,
    format,
    formatDistanceToNowStrict,
    isToday,
    isYesterday,
} from 'date-fns'
import { Fragment, ReactNode, useMemo } from 'react'

import { Badge } from '@/components/ui/Badge'
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/Tooltip'
import UserAvatar from '@/components/ui/UserAvatar.tsx'

/**
 * Who acted, beside the line (Audit board). A person gets their avatar; the
 * API sends no picture for an actor, so it is the initial on a tint. The
 * panel itself, a masked admin and an unattributed action get a glyph on a
 * neutral disc instead, since there is no one to draw.
 */
const ACTOR_GLYPH = {
    staff: IconShieldLock,
    system: IconRobot,
    unknown: IconUserQuestion,
} as const

const ActorMark = ({ actor }: { actor: AuditEntry['actor'] }) => {
    if (actor.type === 'user') {
        return <UserAvatar name={actor.label} className='size-7' />
    }

    const Glyph = ACTOR_GLYPH[actor.type] ?? IconUserQuestion

    return (
        <span
            aria-hidden
            className='bg-hover text-muted-foreground grid size-7 shrink-0 place-items-center rounded-full'
        >
            <Glyph className='size-[15px]' stroke={1.75} />
        </span>
    )
}

/** "4 minutes ago", "Yesterday", "5 days ago". The exact time is on hover. */
const relativeTime = (date: Date): string => {
    const seconds = differenceInSeconds(new Date(), date)

    if (seconds < 60) return t`Just now`
    // Half an hour ago is not "Yesterday" just because midnight was between.
    if (seconds > 12 * 3600 && !isToday(date) && isYesterday(date)) {
        return t`Yesterday`
    }

    return formatDistanceToNowStrict(date, { addSuffix: true })
}

/** The facts under the sentence, apart by small dots. */
const MetaLine = ({ children }: { children: ReactNode[] }) => {
    const parts = children.filter(Boolean)

    return (
        <p className='text-hint flex min-w-0 items-center gap-2 tabular-nums'>
            {parts.map((part, index) => (
                <Fragment key={index}>
                    {index > 0 && (
                        <span
                            aria-hidden
                            className='bg-edge size-[3px] shrink-0 rounded-full'
                        />
                    )}
                    {part}
                </Fragment>
            ))}
        </p>
    )
}

interface Props {
    entry: AuditEntry
    /** The global admin feed names what was acted on; a server's own feed already knows. */
    showSubject?: boolean
}

/**
 * One event: who, what they did and to what, then when, where and from which
 * address, on one row (Audit board). Goes in a `CardContent variant='rows'`.
 *
 * Every name in it is isolated (`<bdi>`, or `isolate()` in the detail), so a
 * name with a direction override can't reverse the words beside it.
 */
const AuditEntryRow = ({ entry, showSubject = false }: Props) => {
    const { sentence, detail } = useMemo(
        () => describeAuditEvent(entry.event, entry.properties),
        [entry.event, entry.properties]
    )

    // A person acting on their own account ("signed in") would name
    // themselves twice, and so would staff in somebody else's.
    const account = entry.actedAs ?? entry.actor
    const subject =
        showSubject &&
        entry.subject &&
        !(
            entry.subject.id !== null &&
            entry.subject.id === account.id &&
            entry.subject.label === account.label
        )
            ? (entry.subject.label ??
              `${subjectTypeLabel(entry.subject.type)} #${entry.subject.id}`)
            : null

    const actorName = (
        <span className='text-foreground font-medium'>
            <bdi>{entry.actor.label}</bdi>
        </span>
    )

    // "Anna Smith, as Wanda Weber," is who the sentence is about.
    const actor = entry.actedAs ? (
        <Translate>
            {actorName}, as <bdi>{entry.actedAs.label}</bdi>,
        </Translate>
    ) : (
        actorName
    )

    return (
        <div
            role='listitem'
            className='text-muted-foreground flex min-h-14 min-w-0 items-center gap-3 py-1.5 pr-4 pl-3'
        >
            <ActorMark actor={entry.actor} />
            <div className='flex min-w-0 flex-1 flex-col'>
                <p className='flex min-w-0 flex-wrap items-center gap-x-1.5'>
                    <span>
                        {sentence ? (
                            <Trans {...sentence} values={{ actor }} />
                        ) : (
                            <>
                                {actor} {entry.event}
                            </>
                        )}
                    </span>
                    {detail && (
                        <Badge
                            variant='subtle'
                            className='max-w-full min-w-0'
                            title={detail}
                        >
                            <span className='truncate'>{detail}</span>
                        </Badge>
                    )}
                </p>
                <MetaLine>
                    {[
                        // Exact timestamp on hover: "3 days ago" is the
                        // readable form, but an investigation needs the real one.
                        <TooltipProvider key='time'>
                            <Tooltip>
                                <TooltipTrigger asChild>
                                    <time
                                        dateTime={entry.createdAt.toISOString()}
                                        className='shrink-0 cursor-default whitespace-nowrap'
                                    >
                                        {relativeTime(entry.createdAt)}
                                    </time>
                                </TooltipTrigger>
                                <TooltipContent>
                                    {format(entry.createdAt, 'PPpp')}
                                </TooltipContent>
                            </Tooltip>
                        </TooltipProvider>,
                        entry.batchSize !== null && entry.batchSize > 1 ? (
                            <BatchEntries
                                key='batch'
                                entry={{
                                    ...entry,
                                    batchSize: entry.batchSize,
                                }}
                            />
                        ) : (
                            subject && (
                                <span
                                    key='subject'
                                    className='max-w-[60%] shrink-0 truncate'
                                >
                                    <AuditSubjectLink subject={entry.subject!}>
                                        <bdi>{subject}</bdi>
                                    </AuditSubjectLink>
                                </span>
                            )
                        ),
                        // Every application token acts as System, so the token
                        // is what tells one integration's changes from another's.
                        entry.token && (
                            <TooltipProvider key='token'>
                                <Tooltip>
                                    <TooltipTrigger asChild>
                                        <span className='inline-flex min-w-0 cursor-default items-center gap-1'>
                                            <IconKey
                                                className='size-3 shrink-0'
                                                aria-hidden
                                            />
                                            <span className='truncate'>
                                                <bdi>{entry.token.name}</bdi>
                                            </span>
                                        </span>
                                    </TooltipTrigger>
                                    <TooltipContent>
                                        {entry.token.id === null
                                            ? t`Revoked API token`
                                            : t`API token`}
                                    </TooltipContent>
                                </Tooltip>
                            </TooltipProvider>
                        ),
                        entry.ip && (
                            <span key='ip' className='truncate'>
                                {entry.ip}
                            </span>
                        ),
                    ]}
                </MetaLine>
            </div>
        </div>
    )
}

export default AuditEntryRow
