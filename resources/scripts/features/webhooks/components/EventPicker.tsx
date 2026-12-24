import { useWebhookEvents } from '@/features/webhooks/api.ts'
import {
    COMMON_EVENT_GROUPS,
    isCommonEvent,
    webhookEventSentence,
} from '@/features/webhooks/event-copy.ts'
import {
    type EventGroup,
    entryMatches,
    groupEvents,
} from '@/features/webhooks/types.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useId, useMemo, useRef, useState } from 'react'

import { Checkbox } from '@/components/ui/Checkbox'
import {
    Collapsible,
    CollapsiblePanel,
    CollapsibleTrigger,
} from '@/components/ui/Collapsible'
import { CollectionErrorState } from '@/components/ui/EmptyStates'
import { SearchInput } from '@/components/ui/Input'
import Skeleton from '@/components/ui/Skeleton.tsx'

interface Props {
    /** Subscription entries: exact event names, or patterns such as `server.*`. */
    value: string[]
    onChange: (value: string[]) => void
    disabled?: boolean
}

interface EventCheckboxProps {
    name: string
    sentence: string | null
    checked: boolean
    disabled?: boolean
    onCheckedChange: (checked: boolean) => void
}

/** One event: what happened, then its name. */
const EventCheckbox = ({
    name,
    sentence,
    checked,
    disabled,
    onCheckedChange,
}: EventCheckboxProps) => (
    <label className={'flex min-w-0 items-start gap-2'}>
        <Checkbox
            className={'mt-0.5'}
            checked={checked}
            disabled={disabled}
            onCheckedChange={next => onCheckedChange(next === true)}
        />
        <span className={'grid min-w-0'}>
            {sentence && <span className={'text-sm'}>{sentence}</span>}
            <span
                className={'text-muted-foreground truncate font-mono text-xs'}
                title={name}
            >
                {name}
            </span>
        </span>
    </label>
)

/**
 * The events a webhook subscribes to: the common ones, each with what it means,
 * then the audit log's, by the first part of their names. Ticking one of those
 * groups subscribes to its pattern (`server.*`), which covers the common events
 * with that prefix and the ones added later.
 */
const EventPicker = ({ value, onChange, disabled }: Props) => {
    const { t, i18n } = useLingui()
    const id = useId()
    const { data: catalog, isLoading, isError, refetch } = useWebhookEvents()
    const [search, setSearch] = useState('')
    const auditLogRef = useRef<HTMLDivElement>(null)

    // The search is the last thing in the dialog, so what it finds would be
    // below the edge. Typing calls a running scroll off, so every change asks
    // again.
    const showResults = () =>
        auditLogRef.current?.scrollIntoView({
            block: 'start',
            behavior: window.matchMedia('(prefers-reduced-motion: reduce)')
                .matches
                ? 'auto'
                : 'smooth',
        })

    const { groups, common, others } = useMemo(() => {
        const events = (catalog ?? []).map(name => ({
            name,
            sentence: webhookEventSentence(name),
        }))

        return {
            groups: groupEvents(catalog ?? []),
            common: events.filter(({ name }) => isCommonEvent(name)),
            others: events.filter(({ name }) => !isCommonEvent(name)),
        }
        // i18n: the sentences are in the panel's language.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [catalog, i18n.locale])

    if (isError && !catalog) {
        return (
            <CollectionErrorState
                className={'rounded-card border'}
                onRetry={refetch}
            />
        )
    }

    if (isLoading || !catalog) {
        return <Skeleton className={'h-40 w-full'} />
    }

    const groupPatterns = groups.map(group => group.pattern)

    // Entries the lists can't show: a narrower pattern like `admin.server.*`
    // set through the API, or an event a later release no longer sends. Kept
    // as their own rows so saving the form doesn't drop them silently.
    const unlisted = value.filter(
        entry => !catalog.includes(entry) && !groupPatterns.includes(entry)
    )

    const coveringPattern = (event: string) =>
        value.find(entry => entry !== event && entryMatches(entry, event))

    const isSelected = (event: string) =>
        value.includes(event) || !!coveringPattern(event)

    const toggleEvent = (event: string, checked: boolean) => {
        if (checked) {
            onChange([...value, event])

            return
        }

        const group = groups.find(group => group.events.includes(event))

        // Unticking one event of a ticked group spells the group out without it.
        if (group && value.includes(group.pattern)) {
            onChange([
                ...value.filter(
                    entry =>
                        entry !== group.pattern && !group.events.includes(entry)
                ),
                ...group.events.filter(name => name !== event),
            ])

            return
        }

        onChange(value.filter(entry => entry !== event))
    }

    const toggleGroup = (group: EventGroup, checked: boolean) => {
        const rest = value.filter(
            entry => entry !== group.pattern && !group.events.includes(entry)
        )

        onChange(checked ? [...rest, group.pattern] : rest)
    }

    const renderEvents = (events: typeof others) => (
        <div className={'grid gap-3 @md:grid-cols-2'}>
            {events.map(({ name, sentence }) => {
                const pattern = coveringPattern(name)

                return (
                    <EventCheckbox
                        key={name}
                        name={name}
                        sentence={sentence}
                        checked={isSelected(name)}
                        // A narrower pattern can't be split here; untick it
                        // above instead.
                        disabled={
                            disabled ||
                            (!!pattern && !groupPatterns.includes(pattern))
                        }
                        onCheckedChange={checked => toggleEvent(name, checked)}
                    />
                )
            })}
        </div>
    )

    const count = (events: typeof others) => (
        <span
            className={
                'text-muted-foreground ml-auto text-xs font-normal tabular-nums'
            }
        >
            {events.filter(({ name }) => isSelected(name)).length}/
            {events.length}
        </span>
    )

    const term = search.trim().toLowerCase()
    const found = others.filter(
        ({ name, sentence }) =>
            name.includes(term) || sentence?.toLowerCase().includes(term)
    )

    return (
        <div className={'flex flex-col gap-2'}>
            {unlisted.length > 0 && (
                <div
                    className={
                        'rounded-card grid gap-3 border p-3 @md:grid-cols-2'
                    }
                >
                    {unlisted.map(entry => (
                        <EventCheckbox
                            key={entry}
                            name={entry}
                            sentence={null}
                            checked
                            disabled={disabled}
                            onCheckedChange={() =>
                                onChange(value.filter(item => item !== entry))
                            }
                        />
                    ))}
                </div>
            )}
            <div className={'rounded-card grid gap-4 border p-3'}>
                {COMMON_EVENT_GROUPS.map(({ prefix, label }) => (
                    <div
                        key={prefix}
                        role={'group'}
                        aria-labelledby={`${id}-${prefix}`}
                        className={'grid gap-2'}
                    >
                        <p
                            id={`${id}-${prefix}`}
                            className={'text-sm font-medium'}
                        >
                            {i18n._(label)}
                        </p>
                        {renderEvents(
                            common.filter(({ name }) =>
                                name.startsWith(`${prefix}.`)
                            )
                        )}
                    </div>
                ))}
            </div>
            <Collapsible
                ref={auditLogRef}
                className={'rounded-card scroll-mt-4 border'}
            >
                <div className={'flex items-center px-3 py-2'}>
                    <CollapsibleTrigger className={'text-foreground min-w-0'}>
                        <span className={'truncate'}>
                            <Trans>Audit log events</Trans>
                        </span>
                        {count(others)}
                    </CollapsibleTrigger>
                </div>
                <CollapsiblePanel>
                    <div className={'border-t p-3'}>
                        <SearchInput
                            value={search}
                            onChange={event => {
                                setSearch(event.target.value)
                                showResults()
                            }}
                            placeholder={t`Search events`}
                            onFocus={showResults}
                            // Enter would save the form around it.
                            onKeyDown={event =>
                                event.key === 'Enter' && event.preventDefault()
                            }
                        />
                    </div>
                    {term !== '' ? (
                        <div className={'border-t p-3'}>
                            {found.length > 0 ? (
                                renderEvents(found)
                            ) : (
                                <p className={'text-muted-foreground text-sm'}>
                                    <Trans>No events found</Trans>
                                </p>
                            )}
                        </div>
                    ) : (
                        groups.map(group => {
                            const events = others.filter(({ name }) =>
                                group.events.includes(name)
                            )
                            const isWhole = value.includes(group.pattern)

                            return events.length === 0 ? null : (
                                <Collapsible
                                    key={group.prefix}
                                    className={'border-t'}
                                >
                                    <div
                                        className={
                                            'flex items-center gap-3 px-3 py-2'
                                        }
                                    >
                                        <Checkbox
                                            aria-label={group.allLabel}
                                            checked={isWhole}
                                            indeterminate={
                                                !isWhole &&
                                                events.some(({ name }) =>
                                                    isSelected(name)
                                                )
                                            }
                                            disabled={disabled}
                                            onCheckedChange={checked =>
                                                toggleGroup(
                                                    group,
                                                    checked === true
                                                )
                                            }
                                        />
                                        <CollapsibleTrigger
                                            className={
                                                'text-foreground min-w-0 flex-1'
                                            }
                                        >
                                            <span className={'truncate'}>
                                                {group.label}
                                            </span>
                                            {count(events)}
                                        </CollapsibleTrigger>
                                    </div>
                                    <CollapsiblePanel>
                                        <div className={'border-t p-3'}>
                                            {renderEvents(events)}
                                        </div>
                                    </CollapsiblePanel>
                                </Collapsible>
                            )
                        })
                    )}
                </CollapsiblePanel>
            </Collapsible>
        </div>
    )
}

export default EventPicker
