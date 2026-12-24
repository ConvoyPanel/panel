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

interface DataTableFacetedFilterProps<TData, TValue> {
    column?: Column<TData, TValue>
    title?: string
    options: Option[]
}

const DataTableFacetedFilter = <TData, TValue>({
    column,
    title,
    options,
}: DataTableFacetedFilterProps<TData, TValue>) => {
    const facets = column?.getFacetedUniqueValues()
    const selectedValues = new Set(column?.getFilterValue() as string[])

    return (
        <Popover>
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
                className='w-[200px] p-0'
                align='start'
            >
                <Command>
                    <CommandInput placeholder={title} />
                    <CommandList>
                        <CommandEmpty>
                            <Trans>No results found.</Trans>
                        </CommandEmpty>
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
                                                'mr-2 flex size-4 items-center justify-center rounded-[5px] [&_svg]:size-3',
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
                                        <span>{option.label}</span>
                                        {!!count && (
                                            <span className='text-faint ml-auto flex h-4 items-center justify-center text-xs tabular-nums'>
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
