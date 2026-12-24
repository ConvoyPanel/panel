import { DataTableFilterField } from '@/types/data-table.ts'
import { useDebouncedValue } from '@mantine/hooks'
import { useQuery } from '@tanstack/react-query'
import { Column } from '@tanstack/react-table'
import { useState } from 'react'

import DataTableFacetedFilter from './DataTableFacetedFilter.tsx'

interface Props<TData> {
    column?: Column<TData>
    title: string
    search: NonNullable<DataTableFilterField<TData>['search']>
}

/** A faceted filter whose values the API searches, such as a list's owners. */
const DataTableSearchFilter = <TData,>({
    column,
    title,
    search,
}: Props<TData>) => {
    const [open, setOpen] = useState(false)
    const [query, setQuery] = useState('')
    const [asked] = useDebouncedValue(query, 200)
    // The ones picked when it opened, so ticking one doesn't move the rows.
    const [picked, setPicked] = useState<string[]>([])

    const { data, isPending } = useQuery({
        ...search(asked, asked ? [] : picked),
        enabled: open,
    })

    return (
        <DataTableFacetedFilter
            column={column}
            title={title}
            options={data ?? []}
            search={{ query, onQueryChange: setQuery, isPending }}
            onOpenChange={next => {
                if (next) {
                    setPicked((column?.getFilterValue() as string[]) ?? [])
                    setQuery('')
                }
                setOpen(next)
            }}
        />
    )
}

export default DataTableSearchFilter
