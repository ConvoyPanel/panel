import NodeMark from '@/features/nodes/components/NodeMark.tsx'
import { cn } from '@/utils'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconCheck, IconSelector } from '@tabler/icons-react'
import { type ReactNode, useState } from 'react'

import {
    Command,
    CommandEmpty,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/Command'
import { useHoldDialogDismiss } from '@/components/ui/Dialog/dismissal.ts'
import { Field, FieldLabel } from '@/components/ui/Field'
import {
    fieldFocus,
    fieldSurface,
    fieldTransition,
} from '@/components/ui/Field/field-styles.ts'
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/Popover'

export interface Destination {
    key: string
    name: string
    /** What tells two rows of one node apart, such as how the server gets there. */
    qualifier?: string | null
    /** Also found by these. */
    keywords?: string[]
    /** What the node does to the server's addresses. */
    badge?: ReactNode
    /** One line about the node: its tags, its free space, the downtime. */
    facts: string
    /** Why it can't be picked. */
    refusal?: string | null
}

interface Props {
    destinations: Destination[]
    value: string | null
    onPick: (key: string) => void
}

/**
 * Where servers go, as one field in the shape of New server's Placement. A
 * node that can't take them stays in the list, grayed out, with why.
 */
const DestinationSelect = ({ destinations, value, onPick }: Props) => {
    const { t } = useLingui()
    const [open, setOpen] = useState(false)
    const picked = destinations.find(({ key }) => key === value)

    useHoldDialogDismiss(open)

    return (
        <Field>
            <FieldLabel htmlFor={'migration-destination'}>
                <Trans>Destination</Trans>
            </FieldLabel>
            <Popover open={open} onOpenChange={setOpen}>
                <PopoverTrigger
                    id={'migration-destination'}
                    render={
                        <button
                            type={'button'}
                            className={cn(
                                fieldSurface,
                                fieldFocus,
                                fieldTransition,
                                'data-popup-open:shadow-focus flex h-11 w-full min-w-0 cursor-default items-center gap-2.5 px-2.5 text-left text-sm'
                            )}
                        >
                            <NodeMark size={'md'} />
                            {picked ? (
                                <>
                                    <span
                                        className={
                                            'flex min-w-0 flex-1 items-baseline gap-2'
                                        }
                                    >
                                        <span
                                            className={
                                                'text-foreground truncate font-medium'
                                            }
                                        >
                                            <bdi>{picked.name}</bdi>
                                        </span>
                                        {picked.qualifier && (
                                            <span
                                                className={
                                                    'text-muted-foreground shrink-0 text-[13px] max-sm:hidden'
                                                }
                                            >
                                                {picked.qualifier}
                                            </span>
                                        )}
                                    </span>
                                    {picked.badge}
                                </>
                            ) : (
                                <span
                                    className={
                                        'text-faint min-w-0 flex-1 truncate'
                                    }
                                >
                                    <Trans>Select a node</Trans>
                                </span>
                            )}
                            <IconSelector
                                aria-hidden
                                className={'text-faint size-3.5 shrink-0'}
                                stroke={2}
                            />
                        </button>
                    }
                />
                <PopoverContent
                    align={'start'}
                    className={'w-(--anchor-width) min-w-80'}
                >
                    <Command defaultValue={value ?? undefined}>
                        <CommandInput placeholder={t`Search nodes`} />
                        <CommandList className={'max-h-[300px]'}>
                            <CommandEmpty>
                                <Trans>No nodes found</Trans>
                            </CommandEmpty>
                            {destinations.map(row => (
                                <DestinationRow
                                    key={row.key}
                                    row={row}
                                    isPicked={row.key === value}
                                    onPick={() => {
                                        onPick(row.key)
                                        setOpen(false)
                                    }}
                                />
                            ))}
                        </CommandList>
                    </Command>
                </PopoverContent>
            </Popover>
        </Field>
    )
}

const DestinationRow = ({
    row,
    isPicked,
    onPick,
}: {
    row: Destination
    isPicked: boolean
    onPick: () => void
}) => {
    const isBlocked = !!row.refusal

    return (
        <CommandItem
            value={row.key}
            keywords={[row.name, ...(row.keywords ?? [])]}
            disabled={isBlocked}
            // The reason has to stay readable, so only the name and mark are
            // dimmed.
            className={'items-start py-2 data-[disabled=true]:opacity-100'}
            onSelect={onPick}
        >
            <NodeMark
                size={'md'}
                className={cn('mt-px', isBlocked && 'opacity-50')}
            />
            <span className={'flex min-w-0 flex-1 flex-col gap-0.5'}>
                <span className={'flex min-w-0 items-center gap-2'}>
                    <span
                        className={cn(
                            'truncate font-medium',
                            isBlocked && 'text-faint'
                        )}
                    >
                        <bdi>{row.name}</bdi>
                    </span>
                    {!isBlocked && row.badge}
                </span>
                <span
                    className={cn(
                        'text-muted-foreground text-[13px] leading-[18px]',
                        !isBlocked && 'truncate'
                    )}
                >
                    {[row.qualifier, row.refusal ?? row.facts]
                        .filter(Boolean)
                        .join(' · ')}
                </span>
            </span>
            <IconCheck
                aria-hidden
                className={cn(
                    'mt-[5px]',
                    isPicked ? 'opacity-100' : 'opacity-0'
                )}
            />
        </CommandItem>
    )
}

export default DestinationSelect
