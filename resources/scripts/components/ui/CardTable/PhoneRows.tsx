import { Key, ReactNode, Ref } from 'react'

import { CardContent } from '@/components/ui/Card'
import { openRow, pressedRow } from '@/components/ui/Table/open-row.ts'
import { RowNameProvider, rowName } from '@/components/ui/Table/row-name.ts'

import type { CardTableColumn } from './CardTable.tsx'

interface Props<T> {
    ref: Ref<HTMLElement>
    rows: T[]
    columns: CardTableColumn<T>[]
    rowKey: (row: T) => Key
    caption: string
}

const isEmpty = (value: ReactNode) =>
    value === null || value === undefined || value === false || value === ''

/** A `CardTable`'s records on a phone: a name, what is known of it, its controls. */
const PhoneRows = <T,>({ ref, rows, columns, rowKey, caption }: Props<T>) => {
    const place = (column: CardTableColumn<T>, index: number) =>
        column.phone ?? (index === 0 ? 'title' : column.header ? 'line' : 'end')

    const cells = (row: T, ...places: string[]) =>
        columns
            .filter((column, index) => places.includes(place(column, index)))
            .map(column => ({ column, value: column.cell(row) }))
            .filter(({ value }) => !isEmpty(value))

    return (
        <CardContent
            ref={ref}
            variant={'rows'}
            role={'list'}
            aria-label={caption}
            onClick={openRow}
            className={pressedRow}
        >
            {rows.map(row => {
                const lines = cells(row, 'line', 'labeled')
                const end = cells(row, 'end')

                return (
                    <RowNameProvider key={rowKey(row)} value={rowName(row)}>
                        <div
                            role={'listitem'}
                            className={'flex items-center gap-3 px-4 py-3'}
                        >
                            <div
                                className={
                                    'flex min-w-0 flex-1 flex-col items-start gap-1'
                                }
                            >
                                {cells(row, 'title').length > 0 && (
                                    <div
                                        className={
                                            'flex max-w-full min-w-0 items-center gap-2'
                                        }
                                    >
                                        {cells(row, 'title').map(
                                            ({ column, value }) => (
                                                <div
                                                    key={column.key}
                                                    className={'min-w-0'}
                                                >
                                                    {value}
                                                </div>
                                            )
                                        )}
                                    </div>
                                )}
                                {lines.length > 0 && (
                                    <div
                                        className={
                                            'text-hint text-muted-foreground flex max-w-full flex-wrap items-center gap-x-3 gap-y-1'
                                        }
                                    >
                                        {lines.map(({ column, value }) => (
                                            <div
                                                key={column.key}
                                                className={
                                                    'flex max-w-full min-w-0 items-center gap-1 [overflow-wrap:anywhere] empty:hidden'
                                                }
                                            >
                                                {column.phone === 'labeled' && (
                                                    <span
                                                        className={'shrink-0'}
                                                    >
                                                        {column.header}
                                                    </span>
                                                )}
                                                {value}
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>
                            {end.length > 0 && (
                                <div
                                    className={
                                        'flex shrink-0 items-center gap-3'
                                    }
                                >
                                    {end.map(({ column, value }) => (
                                        <div
                                            key={column.key}
                                            className={'empty:hidden'}
                                        >
                                            {value}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </RowNameProvider>
                )
            })}
        </CardContent>
    )
}

export default PhoneRows
