import { cn } from '@/utils'
import { PaginatedResult } from '@/utils/http.ts'
import { useLingui } from '@lingui/react/macro'
import { useDebouncedValue } from '@mantine/hooks'
import { useInfiniteQuery } from '@tanstack/react-query'
import { CommandLoading } from 'cmdk'
import { ReactNode, useId, useState } from 'react'

import { Button } from '@/components/ui/Button'
import {
    Command,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/Command'
import { useHoldDialogDismiss } from '@/components/ui/Dialog/dismissal.ts'
import {
    FormControl,
    FormDescription,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/Form'
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/Popover'
import { ScrollArea } from '@/components/ui/ScrollArea'
import Spinner from '@/components/ui/Spinner.tsx'

export interface ResourceComboBoxFormProps<T> {
    queryKey: string
    accessorKey: keyof T
    name: string
    fetcher: (query: string, page: number) => Promise<PaginatedResult<T>>
    renderItem: (item: T, isSelected: boolean) => ReactNode
    /** Gets the chosen item while the list has it. */
    renderTrigger: (selected?: T) => ReactNode
    label: string
    searchPlaceholder?: string
    nothingFoundMessage?: ReactNode
    description?: ReactNode
}

const CommandSpinner = () => {
    return (
        <CommandLoading className='grid place-items-center py-4'>
            <Spinner className='size-6' />
        </CommandLoading>
    )
}

const ResourceComboboxForm = <T,>({
    queryKey,
    accessorKey,
    name,
    fetcher,
    renderItem,
    renderTrigger,
    label,
    searchPlaceholder,
    nothingFoundMessage,
    description,
}: ResourceComboBoxFormProps<T>) => {
    const { t } = useLingui()
    const [open, setOpen] = useState(false)
    const [query, setQuery] = useState('')

    /*
     * The list portals out of any dialog this sits in, so the click that dismisses it would
     * otherwise read to that dialog as a press outside itself and close the form too.
     */
    useHoldDialogDismiss(open)
    const [debouncedQuery] = useDebouncedValue(query, 300)
    const listId = useId()

    const {
        data,
        fetchNextPage,
        hasNextPage,
        isFetchingNextPage,
        isLoading: isLoadingResults,
    } = useInfiniteQuery<PaginatedResult<T>>({
        queryKey: [queryKey, debouncedQuery],
        queryFn: ({ pageParam = 1 }) =>
            fetcher(debouncedQuery, pageParam as number),
        initialPageParam: 1,
        getNextPageParam: (lastPage, allPages) => {
            if (lastPage.items.length < lastPage.pagination.perPage) {
                return undefined
            }
            return allPages.length + 1
        },
    })

    const pages = data?.pages ?? []
    const isEmpty = pages[0]?.items.length === 0

    const selectedItem = (value: unknown) =>
        pages
            .flatMap(page => page.items)
            .find(item => String(item[accessorKey]) === String(value))

    return (
        <FormField
            name={name}
            render={({ field, formState }) => (
                <FormItem>
                    <FormLabel>{label}</FormLabel>
                    <Popover
                        open={open}
                        // Not disabled while saving (see InputForm), but it
                        // doesn't open either.
                        onOpenChange={next =>
                            setOpen(next && !formState.isSubmitting)
                        }
                    >
                        <FormControl>
                            <PopoverTrigger asChild>
                                <Button
                                    type={'button'}
                                    variant={'outline'}
                                    role={'combobox'}
                                    aria-expanded={open}
                                    aria-controls={listId}
                                    aria-autocomplete={'list'}
                                    // A field that opens a list, not a
                                    // button: the 36px field's height, padding
                                    // and weight.
                                    className={cn(
                                        'dark:bg-input/30 h-9 w-full justify-between px-3 text-left font-normal tabular-nums',
                                        !field.value && 'text-faint'
                                    )}
                                >
                                    {renderTrigger(selectedItem(field.value))}
                                </Button>
                            </PopoverTrigger>
                        </FormControl>
                        <PopoverContent id={listId} className='w-md p-0'>
                            <Command
                                shouldFilter={false}
                                total={pages[0]?.pagination.total}
                            >
                                <CommandInput
                                    value={query}
                                    onValueChange={setQuery}
                                    placeholder={
                                        searchPlaceholder ?? t`Search...`
                                    }
                                    aria-label={
                                        searchPlaceholder ?? t`Search ${label}`
                                    }
                                />
                                <CommandList>
                                    <ScrollArea
                                        onBottomReached={() => {
                                            if (
                                                hasNextPage &&
                                                !isFetchingNextPage
                                            ) {
                                                fetchNextPage()
                                            }
                                        }}
                                        className='h-[300px]'
                                    >
                                        {isLoadingResults ? (
                                            <CommandSpinner />
                                        ) : (
                                            isEmpty && (
                                                <CommandEmpty>
                                                    {nothingFoundMessage ??
                                                        t`No results found`}
                                                </CommandEmpty>
                                            )
                                        )}
                                        <CommandGroup>
                                            {pages.map(pageData =>
                                                pageData.items.map(
                                                    (item: T) => {
                                                        const rawVal = (
                                                            item as any
                                                        )[accessorKey]
                                                        if (
                                                            rawVal ===
                                                                undefined ||
                                                            rawVal === null
                                                        )
                                                            return null
                                                        const strVal =
                                                            String(rawVal)
                                                        return (
                                                            <CommandItem
                                                                key={strVal}
                                                                value={strVal}
                                                                onSelect={val => {
                                                                    field.onChange(
                                                                        val
                                                                    )
                                                                    setOpen(
                                                                        false
                                                                    )
                                                                }}
                                                            >
                                                                {renderItem(
                                                                    item,
                                                                    field.value ===
                                                                        String(
                                                                            (
                                                                                item as any
                                                                            )[
                                                                                accessorKey
                                                                            ]
                                                                        )
                                                                )}
                                                            </CommandItem>
                                                        )
                                                    }
                                                )
                                            )}
                                        </CommandGroup>
                                        {isFetchingNextPage && (
                                            <CommandSpinner />
                                        )}
                                    </ScrollArea>
                                </CommandList>
                            </Command>
                        </PopoverContent>
                    </Popover>
                    {description && (
                        <FormDescription>{description}</FormDescription>
                    )}
                    <FormMessage />
                </FormItem>
            )}
        />
    )
}

export default ResourceComboboxForm
