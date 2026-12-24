import { Option } from '@/types/data-table.ts'
import { cn } from '@/utils'
import { Trans } from '@lingui/react/macro'
import { IconCheck, IconChevronDown } from '@tabler/icons-react'
import { Column } from '@tanstack/react-table'

import { Badge } from '@/components/ui/Badge'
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
import Spinner from '@/components/ui/Spinner.tsx'

interface DataTableFacetedFilterProps<TData, TValue> {
    column?: Column<TData, TValue>
    title?: string
    options: Option[]
    /** For options that come from a search: what was typed, and whether an answer is on its way. */
    search?: {
        query: string
        onQueryChange: (query: string) => void
        isPending: boolean
    }
    onOpenChange?: (open: boolean) => void
}

const DataTableFacetedFilter = <TData, TValue>({
    column,
    title,
    options,
    search,
    onOpenChange,
}: DataTableFacetedFilterProps<TData, TValue>) => {
    const facets = column?.getFacetedUniqueValues()
    const selectedValues = new Set(column?.getFilterValue() as string[])

    return (
        <Popover onOpenChange={onOpenChange}>
            <PopoverTrigger asChild>
                {/* A 34px secondary button with a chevron, like the Nodes
                    board's Tags filter; the count of picked values sits in it. */}
                <Button variant='outline' className='pr-2.5'>
                    {title}
                    {selectedValues?.size > 0 && (
                        <Badge className='tabular-nums'>
                            {selectedValues.size}
                        </Badge>
                    )}
                    <IconChevronDown className='text-faint size-3.5' />
                </Button>
            </PopoverTrigger>
            <PopoverContent
                aria-label={title}
                className={cn('p-0', search ? 'w-72' : 'w-[200px]')}
                align='start'
            >
                <Command shouldFilter={!search}>
                    <CommandInput
                        placeholder={title}
                        value={search?.query}
                        onValueChange={search?.onQueryChange}
                    />
                    <CommandList>
                        {search?.isPending ? (
                            <div className='grid h-16 place-items-center'>
                                <Spinner className='size-5' />
                            </div>
                        ) : (
                            <CommandEmpty>
                                <Trans>No results found.</Trans>
                            </CommandEmpty>
                        )}
                        <CommandGroup>
                            {options.map(option => {
                                const isSelected = selectedValues.has(
                                    option.value
                                )
                                const count =
                                    option.count ?? facets?.get(option.value)
                                return (
                                    <CommandItem
                                        key={option.value}
                                        // cmdk goes by the text otherwise, and
                                        // two people can have the same name.
                                        value={
                                            search ? option.value : undefined
                                        }
                                        onSelect={() => {
                                            if (isSelected) {
                                                selectedValues.delete(
                                                    option.value
                                                )
                                            } else {
                                                selectedValues.add(option.value)
                                            }
                                            const filterValues =
                                                Array.from(selectedValues)
                                            column?.setFilterValue(
                                                filterValues.length
                                                    ? filterValues
                                                    : undefined
                                            )
                                        }}
                                    >
                                        <div
                                            className={cn(
                                                'mr-2 flex size-4 shrink-0 items-center justify-center rounded-[5px] [&_svg]:size-3',
                                                isSelected
                                                    ? 'bg-primary text-primary-foreground'
                                                    : 'shadow-[inset_0_0_0_1px_var(--edge)] [&_svg]:invisible'
                                            )}
                                        >
                                            <IconCheck />
                                        </div>
                                        {option.icon && (
                                            <option.icon className='text-muted-foreground mr-2 h-4 w-4' />
                                        )}
                                        <span className='flex min-w-0 flex-col'>
                                            <span className='truncate'>
                                                {option.label}
                                            </span>
                                            {option.description && (
                                                <span className='text-hint text-muted-foreground truncate'>
                                                    {option.description}
                                                </span>
                                            )}
                                        </span>
                                        {!!count && (
                                            <span className='text-faint ml-auto flex h-4 items-center justify-center pl-2 text-xs tabular-nums'>
                                                {count}
                                            </span>
                                        )}
                                    </CommandItem>
                                )
                            })}
                        </CommandGroup>
                        {selectedValues.size > 0 && (
                            <>
                                <CommandSeparator />
                                <CommandGroup>
                                    <CommandItem
                                        onSelect={() =>
                                            column?.setFilterValue(undefined)
                                        }
                                        className='justify-center text-center'
                                    >
                                        <Trans>Clear filters</Trans>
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

export default DataTableFacetedFilter
