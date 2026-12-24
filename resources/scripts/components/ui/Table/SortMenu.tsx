import { cn } from '@/utils'
import { Trans } from '@lingui/react/macro'
import { ReactNode } from 'react'

import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/DropdownMenu'

import { SortIcon } from './SortButton.tsx'

/** The list's own order, which is no sort at all. */
const DEFAULT = '__default__'

export interface Sort {
    id: string
    desc: boolean
}

interface Props {
    columns: { id: string; title: ReactNode }[]
    sort: Sort | undefined
    onSort: (sort: Sort | undefined) => void
    className?: string
}

/**
 * The phone layout's label row. It has no column headers to tap, so the
 * sortable columns are a menu, on the tray where the headers would be.
 */
const SortMenu = ({ columns, sort, onSort, className }: Props) => {
    const sorted = columns.find(column => column.id === sort?.id)

    if (columns.length === 0) return null

    return (
        <div
            className={cn(
                'text-muted-foreground flex px-4 pt-1.5 pb-2 text-[13px]',
                className
            )}
        >
            <DropdownMenu>
                <DropdownMenuTrigger className='focus-visible:shadow-focus relative -mx-1 inline-flex items-center gap-1 rounded-[5px] px-1 outline-none after:absolute after:-inset-x-3 after:-inset-y-3'>
                    <span>
                        <Trans context={'order a list'}>Sort</Trans>
                    </span>
                    {sorted && (
                        <span className='text-foreground'>{sorted.title}</span>
                    )}
                    <SortIcon
                        sorted={
                            sorted && sort
                                ? sort.desc
                                    ? 'desc'
                                    : 'asc'
                                : false
                        }
                    />
                </DropdownMenuTrigger>
                <DropdownMenuContent align='start' className='min-w-44'>
                    <DropdownMenuRadioGroup
                        value={sorted?.id ?? DEFAULT}
                        onValueChange={id =>
                            onSort(
                                id === DEFAULT
                                    ? undefined
                                    : { id, desc: sort?.desc ?? false }
                            )
                        }
                    >
                        <DropdownMenuRadioItem value={DEFAULT}>
                            <Trans context={'order of a list'}>Default</Trans>
                        </DropdownMenuRadioItem>
                        {columns.map(({ id, title }) => (
                            <DropdownMenuRadioItem key={id} value={id}>
                                {title}
                            </DropdownMenuRadioItem>
                        ))}
                    </DropdownMenuRadioGroup>
                    {sorted && (
                        <>
                            <DropdownMenuSeparator />
                            <DropdownMenuRadioGroup
                                value={sort?.desc ? 'desc' : 'asc'}
                                onValueChange={direction =>
                                    onSort({
                                        id: sorted.id,
                                        desc: direction === 'desc',
                                    })
                                }
                            >
                                <DropdownMenuRadioItem value='asc'>
                                    <Trans>Ascending</Trans>
                                </DropdownMenuRadioItem>
                                <DropdownMenuRadioItem value='desc'>
                                    <Trans>Descending</Trans>
                                </DropdownMenuRadioItem>
                            </DropdownMenuRadioGroup>
                        </>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    )
}

export default SortMenu
