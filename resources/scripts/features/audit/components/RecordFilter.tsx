import type { PaginatedResult } from '@/utils/http.ts'
import { Trans } from '@lingui/react/macro'
import { useDebouncedValue } from '@mantine/hooks'
import { IconCheck, IconChevronDown } from '@tabler/icons-react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import {
    Command,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
    CommandSeparator,
} from '@/components/ui/Command'
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/Popover'

const PER_PAGE = 10

interface Row {
    id: number
    name: string
}

interface Props<T extends Row> {
    /** What it filters by, on the button while nothing is picked. */
    title: string
    searchPlaceholder: string
    queryKey: string
    fetcher: (search: string, perPage: number) => Promise<PaginatedResult<T>>
    detail: (row: T) => string
    value: number | null
    /** The picked record's name, once it is known. */
    selected?: string
    onChange: (id: number | null) => void
}

/** Narrows a list to one user or one server, found by searching for it. */
const RecordFilter = <T extends Row>({
    title,
    searchPlaceholder,
    queryKey,
    fetcher,
    detail,
    value,
    selected,
    onChange,
}: Props<T>) => {
    const [open, setOpen] = useState(false)
    const [search, setSearch] = useState('')
    const [settled] = useDebouncedValue(search.trim(), 250)

    const { data, isPending } = useQuery({
        queryKey: ['admin', 'audit-filter', queryKey, settled],
        queryFn: () => fetcher(settled, PER_PAGE),
        enabled: open,
        placeholderData: keepPreviousData,
    })

    const pick = (id: number | null) => {
        onChange(id)
        setOpen(false)
        setSearch('')
    }

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverTrigger asChild>
                <Button variant='outline' className='max-w-60 pr-2.5'>
                    <span className='truncate'>
                        {value === null ? (
                            title
                        ) : (
                            <>
                                {title}: <bdi>{selected ?? `#${value}`}</bdi>
                            </>
                        )}
                    </span>
                    <IconChevronDown className='text-faint size-3.5' />
                </Button>
            </PopoverTrigger>
            <PopoverContent className='w-72 p-0' align='start'>
                <Command shouldFilter={false}>
                    <CommandInput
                        value={search}
                        onValueChange={setSearch}
                        placeholder={searchPlaceholder}
                    />
                    <CommandList>
                        {!isPending && (
                            <CommandEmpty>
                                <Trans>No results found.</Trans>
                            </CommandEmpty>
                        )}
                        <CommandGroup>
                            {data?.items.map(row => (
                                <CommandItem
                                    key={row.id}
                                    value={String(row.id)}
                                    onSelect={() => pick(row.id)}
                                >
                                    <span className='flex min-w-0 flex-1 flex-col'>
                                        <span className='truncate font-medium'>
                                            <bdi>{row.name}</bdi>
                                        </span>
                                        <span className='text-hint text-muted-foreground truncate'>
                                            <bdi>{detail(row)}</bdi>
                                        </span>
                                    </span>
                                    {row.id === value && (
                                        <IconCheck aria-hidden />
                                    )}
                                </CommandItem>
                            ))}
                        </CommandGroup>
                        {value !== null && (
                            <>
                                <CommandSeparator />
                                <CommandGroup>
                                    <CommandItem
                                        value='clear'
                                        onSelect={() => pick(null)}
                                        className='justify-center text-center'
                                    >
                                        <Trans>Clear filter</Trans>
                                    </CommandItem>
                                </CommandGroup>
                            </>
                        )}
                    </CommandList>
                </Command>
            </PopoverContent>
        </Popover>
    )
}

export default RecordFilter
