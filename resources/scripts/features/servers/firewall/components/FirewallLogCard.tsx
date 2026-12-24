import {
    type FirewallLogEntry,
    type FirewallOptions,
    isLogging,
    useFirewallLog,
    useFirewallOptions,
    withLogging,
} from '@/features/servers/firewall/api.ts'
import useUpdateFirewallOptions from '@/features/servers/firewall/use-update-options.ts'
import { i18n } from '@lingui/core'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import {
    IconArrowDown,
    IconArrowUp,
    IconLogs,
    IconRefresh,
} from '@tabler/icons-react'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { Switch } from '@/components/ui/Switch'

/** Entries a page. The first page is asked for by the page around the card. */
export const PAGE_SIZE = 50

const actionStyles = {
    ACCEPT: 'text-success-text',
    DROP: 'text-danger-text',
    REJECT: 'text-danger-text',
} as const

const formatTime = (value: string | null): string => {
    if (!value) return '—'

    const date = new Date(value)

    return Number.isNaN(date.getTime())
        ? '—'
        : date.toLocaleTimeString(i18n.locale, {
              hour: '2-digit',
              minute: '2-digit',
              second: '2-digit',
          })
}

/**
 * One log line. The parsed fields are best-effort -- Proxmox's format is not a
 * contract -- so a line that did not parse still shows, as its raw text.
 */
const LogRow = ({ entry }: { entry: FirewallLogEntry }) => {
    if (!entry.action && !entry.sourceAddress) {
        return (
            <li
                className={
                    'text-muted-foreground border-b px-4 py-1.5 font-mono text-xs break-all last:border-b-0'
                }
            >
                {entry.raw}
            </li>
        )
    }

    return (
        <li
            className={
                'flex flex-wrap items-center gap-x-3 border-b px-4 py-1.5 font-mono text-xs last:border-b-0 sm:flex-nowrap'
            }
            title={entry.raw}
        >
            <span
                className={'text-muted-foreground w-20 shrink-0 tabular-nums'}
            >
                {formatTime(entry.loggedAt)}
            </span>

            <span
                className={`w-14 shrink-0 font-semibold tracking-wide ${entry.action ? actionStyles[entry.action] : ''}`}
            >
                {entry.action}
            </span>

            <span className={'text-muted-foreground w-4 shrink-0'}>
                {entry.direction === 'in' ? (
                    <IconArrowDown className={'size-3'} />
                ) : entry.direction === 'out' ? (
                    <IconArrowUp className={'size-3'} />
                ) : null}
            </span>

            {/* On a phone the addresses get a line of their own: they are what
                the log is read for, and half of one says nothing. */}
            <span
                className={
                    'order-last min-w-0 basis-full break-all sm:order-none sm:flex-1 sm:basis-0 sm:truncate'
                }
            >
                {entry.sourceAddress ?? '?'}
                <span className={'text-muted-foreground px-1.5'}>→</span>
                {entry.destinationAddress ?? '?'}
            </span>

            <span className={'text-muted-foreground shrink-0'}>
                {entry.protocol}
                {entry.destinationPort != null && `/${entry.destinationPort}`}
            </span>
        </li>
    )
}

/** Which directions are recording, for the bar's status line. */
const describeLoggedDirections = (options: FirewallOptions): string => {
    const inbound = isLogging(options.inboundLogLevel)
    const outbound = isLogging(options.outboundLogLevel)

    if (inbound && outbound) {
        return t`Logging unmatched inbound and outbound traffic`
    }

    return inbound
        ? t`Logging unmatched inbound traffic`
        : t`Logging unmatched outbound traffic`
}

interface Props {
    uuid: string
    /** False for a shared user who may only look. */
    canEdit: boolean
}

/**
 * What the firewall actually did, most recent first.
 *
 * With nothing to show and nothing configured to log, this collapses to its own
 * header and the switch that would fill it. The card it replaced spent a third
 * of the page telling the reader to go and find a control in a different card
 * at the top of the screen.
 */
const FirewallLogCard = ({ uuid, canEdit }: Props) => {
    const [start, setStart] = useState(0)
    const [autoRefresh, setAutoRefresh] = useState(false)

    const { data: options } = useFirewallOptions(uuid)
    const { mutate: saveOptions, isPending: isSavingOptions } =
        useUpdateFirewallOptions(uuid)

    // Only meaningful while looking at the newest page; refreshing under a user
    // who has paged back would pull the ground out from under them.
    const isLive = autoRefresh && start === 0

    const {
        data: entries,
        isLoading,
        isError,
        error,
        isFetching,
        refetch,
    } = useFirewallLog(uuid, start, PAGE_SIZE, isLive ? 10_000 : false)

    /*
     * The default policy is not the only thing that writes to this log -- an
     * individual rule can set its own log level too. So an empty list is only
     * evidence that nothing is configured when the policies also say so, and
     * entries are shown whenever they exist regardless of these switches.
     */
    const isLoggingUnmatched =
        options !== undefined &&
        (isLogging(options.inboundLogLevel) ||
            isLogging(options.outboundLogLevel))

    const count = entries?.length ?? 0
    const hasEntries = count > 0
    const first = start + 1
    const last = start + count

    // `options !== undefined` is part of the condition, not a null guard: the
    // two queries settle independently, and without it the card renders its
    // dormant one-liner for a frame while the options are still in flight.
    const isDormant =
        !isLoading &&
        !isError &&
        options !== undefined &&
        !hasEntries &&
        !isLoggingUnmatched

    const status = isDormant
        ? t`Nothing is being logged`
        : options && isLoggingUnmatched
          ? describeLoggedDirections(options)
          : options && !isError && !isLoading
            ? t`Logged by individual rules`
            : null

    return (
        <Card>
            <CardContent variant={'flush'}>
                {/* A plain bar rather than CardHeader: this card sits under the
                    ledger, whose chains use the same bar, and a title-plus-sentence
                    header here would read as a third unrelated surface. */}
                <div
                    className={
                        'flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3'
                    }
                >
                    <h2 className={'font-medium'}>
                        <Trans>Recent activity</Trans>
                    </h2>
                    <span className={'text-muted-foreground text-xs'}>
                        {status}
                    </span>
                    <span className={'flex-1'} />

                    {isDormant ? (
                        canEdit && (
                            <Button
                                variant={'outline'}
                                size={'sm'}
                                // Longer than a phone is wide in German.
                                className={
                                    'h-auto min-h-7 shrink py-1 whitespace-normal'
                                }
                                loading={isSavingOptions}
                                onClick={() =>
                                    options &&
                                    saveOptions(
                                        withLogging(options, 'in', true)
                                    )
                                }
                            >
                                <Trans>Log dropped inbound traffic</Trans>
                            </Button>
                        )
                    ) : (
                        <>
                            <label
                                className={
                                    'text-muted-foreground flex items-center gap-2 text-xs'
                                }
                            >
                                <Trans>Live</Trans>
                                <Switch
                                    checked={autoRefresh}
                                    onCheckedChange={setAutoRefresh}
                                    disabled={start !== 0}
                                />
                            </label>
                            <Button
                                variant={'outline'}
                                size={'sm'}
                                onClick={() => refetch()}
                                loading={isFetching}
                                icon={<IconRefresh className={'size-4'} />}
                            >
                                <Trans>Refresh</Trans>
                            </Button>
                        </>
                    )}
                </div>

                {!isDormant && (
                    <>
                        <div className={'border-t'}>
                            {isLoading ? (
                                <Skeleton className={'m-4 h-24'} />
                            ) : isError && !entries ? (
                                <CollectionErrorState
                                    error={error}
                                    onRetry={refetch}
                                />
                            ) : hasEntries ? (
                                <ul>
                                    {(entries ?? []).map(entry => (
                                        <LogRow
                                            key={entry.lineNumber}
                                            entry={entry}
                                        />
                                    ))}
                                </ul>
                            ) : (
                                <SimpleEmptyState
                                    icon={IconLogs}
                                    illustration={'shield'}
                                    title={t`Nothing logged yet`}
                                    description={t`Packets will appear here as the firewall logs them.`}
                                />
                            )}
                        </div>

                        {(hasEntries || start > 0) && (
                            <div
                                className={
                                    'text-muted-foreground flex items-center gap-3 border-t px-4 py-3 text-xs'
                                }
                            >
                                <span>
                                    {isLive
                                        ? plural(count, {
                                              one: 'Latest # entry',
                                              other: 'Latest # entries',
                                          })
                                        : t`Entries ${first}–${last}`}
                                </span>
                                <span className={'flex-1'} />
                                <Button
                                    variant={'outline'}
                                    size={'sm'}
                                    disabled={start === 0}
                                    onClick={() =>
                                        setStart(Math.max(start - PAGE_SIZE, 0))
                                    }
                                >
                                    <Trans>Newer</Trans>
                                </Button>
                                <Button
                                    variant={'outline'}
                                    size={'sm'}
                                    disabled={count < PAGE_SIZE}
                                    onClick={() => setStart(start + PAGE_SIZE)}
                                >
                                    <Trans>Older</Trans>
                                </Button>
                            </div>
                        )}
                    </>
                )}
            </CardContent>
        </Card>
    )
}

export default FirewallLogCard
