import { useControllableState } from '@/hooks/use-controllable-state.ts'
import useListMemory, { useRowMemory } from '@/hooks/use-list-memory.ts'
import useRowTransition from '@/hooks/use-row-transition.ts'
import { cn } from '@/utils'
import { type SortValue, sortRows } from '@/utils/sort-rows.ts'
import { useMediaQuery } from '@mantine/hooks'
import type { SortingState } from '@tanstack/react-table'
import { clsx } from 'clsx'
import { Key, ReactNode, useLayoutEffect, useRef, useState } from 'react'

import {
    CardContent,
    CardFooter,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
import Skeleton from '@/components/ui/Skeleton.tsx'
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/Table'
import SortButton, { ariaSort } from '@/components/ui/Table/SortButton.tsx'
import SortMenu from '@/components/ui/Table/SortMenu.tsx'
import { RowNameProvider, rowName } from '@/components/ui/Table/row-name.ts'

import PhoneRows from './PhoneRows.tsx'

/**
 * A list of records as a tray's content: the column labels in the tray, the
 * rows in the white card under them, and an optional text footer in the tray.
 * It goes straight inside `Card`, not inside a `CardContent`.
 *
 * What the component decides, so a call site cannot get it wrong:
 *
 *  - **Labels are the tray's label row**, 13px muted on the gray, not a band
 *    inside the card. A tray has a title row or a label row, never both: give
 *    a titled table `title`, and the title takes the first column's label
 *    (the Dashboard board's Nodes card).
 *  - **Rows are 48px, divided by hairlines**, values in ink. Secondary text
 *    sets `text-muted-foreground` on its column.
 *  - **Columns hug their content**, and exactly one takes the slack (the last,
 *    unless a column says `fill`). A single-column table gets an empty spacer
 *    so its values stay left rather than centering across the card.
 *  - **The label row appears only when it says something**: a title, or a
 *    labeled column with a neighbor. A lone column of addresses under the
 *    word "Address" is a band that says nothing.
 *  - **A label sorts when its column says by what** (`sortBy`): ascending,
 *    descending, then back to the order the rows came in.
 *  - **It scrolls rather than overhangs.** Labels and rows scroll sideways
 *    together inside the tray. On a phone nothing says that more is past the
 *    edge, so a table wider than one sets `stackOnPhone`.
 *
 * @example
 * <Card>
 *     <CardTable
 *         title={'Nodes'}
 *         caption={'Nodes and their allocation'}
 *         rows={nodes}
 *         rowKey={node => node.id}
 *         columns={columns}
 *         footer={<><p>Gateway 203.0.113.1</p><p>5 of 7</p></>}
 *     />
 * </Card>
 */
export interface CardTableColumn<T> {
    key: string
    /** Column label. Omit for a column that names itself: a chip, an action. */
    header?: ReactNode
    /** Takes the row's leftover width. Defaults to the last column. */
    fill?: boolean
    align?: 'left' | 'right'
    /** Classes for this column's body cells. */
    className?: string
    /** Classes for this column's label cell, where they must differ. */
    headerClassName?: string
    /**
     * What a row sorts by. Makes the label sort the rows, which start in the
     * order they are given.
     */
    sortBy?: (row: T) => SortValue
    /**
     * Makes the label sort without `sortBy`, for a list the server sorts: the
     * rows stay as given, and `setSorting` says what to ask for.
     */
    sortable?: boolean
    cell: (row: T) => ReactNode
    /**
     * Where the value goes in a stacked row on a phone (`stackOnPhone`): the
     * first line, the lines under it, with the column's label before it, or
     * the row's end. The first column is the title, a column without a label
     * goes to the end, and the rest are lines.
     */
    phone?: 'title' | 'line' | 'labeled' | 'end' | 'hide'
}

interface Props<T> {
    /** Undefined while they load: gray rows stand in for them. */
    rows: T[] | undefined
    columns: CardTableColumn<T>[]
    rowKey: (row: T) => Key
    /** Names the table for screen readers. Required: a table is not a layout. */
    caption: string
    /**
     * The tray's title, set in the first column's label cell (14/20, ink) with
     * the other labels on the same line.
     */
    title?: ReactNode
    /** Replaces the rows, in the white card, when there are none. */
    empty?: ReactNode
    /**
     * Text in the tray under the card: shared facts on the left, a count on
     * the right. Two children lay themselves out; one sits on the left. For
     * an action, put a `CardFooter` after the table instead.
     */
    footer?: ReactNode
    /**
     * A Tailwind `max-h-*` for the table, past which the rows scroll under
     * sticky labels (`max-h-72` is about five rows).
     *
     * For a card that sits beside something editable: without it every extra
     * row pushes its neighbor down the page. A card that is free to grow
     * should cut the list instead and link out.
     */
    maxHeight?: string
    /**
     * On a phone, one row of two or three lines per record in place of the
     * table, for one whose columns don't fit in 340px. `phone` on a column
     * says where its value goes.
     */
    stackOnPhone?: boolean
    /**
     * Fill the tray's height when a grid row stretches it beside a taller
     * card: the rows share out the spare height, as `CardContent
     * variant='rows'` does, instead of leaving gray under the table. A row
     * grows to 72px at most (1.5 times its 48px); past that the rest stays
     * white under the last row.
     */
    stretch?: boolean
    /**
     * The sort, by column key, for a page that keeps it in the URL
     * (`useUrlSort`). Left out, the table keeps its own.
     */
    sorting?: SortingState
    setSorting?: (sorting: SortingState) => void
    /**
     * What the page filters the rows by, if anything, so they don't move as if
     * sorted.
     */
    filter?: string
    className?: string
}

/** A stretched row grows to 1.5 times its 48px and no further. */
const GROWN_ROW = 72

/**
 * The least spare height worth a white space of its own under the rows: it
 * carries the card's 8px bottom corners. Less than that the rows take too.
 * The filler appears at 12px and goes at 8px, so a pixel of rounding cannot
 * flip it back and forth.
 */
const SPARE_ON = 12
const SPARE_OFF = 8

/**
 * Whether a stretched table's rows have reached their cap, so the rest of the
 * spare height goes to an empty row under them.
 *
 * A table cannot cap its rows in CSS: it hands spare height to its rows with
 * no notion of a maximum, and `max-height` on a row does nothing. So the
 * table measures itself whenever its box changes size. Uncapped, the rows
 * share the spare height and the first one says whether they passed the cap;
 * capped, the rows are 72px and the filler's height says whether there is
 * still enough left over for it.
 */
const useCappedRows = (enabled: boolean, rowCount: number) => {
    const tableRef = useRef<HTMLTableElement>(null)
    const [capped, setCapped] = useState(false)

    useLayoutEffect(() => {
        const table = tableRef.current
        const container = table?.parentElement

        if (!enabled || !table || !container || rowCount === 0) {
            setCapped(false)

            return
        }

        const measure = () => {
            const body = table.tBodies[0]
            const filler = body?.querySelector<HTMLElement>(
                '[data-slot=table-filler]'
            )

            if (filler) {
                setCapped(filler.offsetHeight >= SPARE_OFF)
            } else if (body?.rows[0]) {
                setCapped(
                    body.rows[0].offsetHeight > GROWN_ROW + SPARE_ON / rowCount
                )
            }
        }

        const observer = new ResizeObserver(measure)
        observer.observe(container)

        return () => observer.disconnect()
    }, [enabled, rowCount, capped])

    return { tableRef, capped: enabled && capped }
}

const CardTable = <T,>({
    rows: givenRows,
    columns,
    rowKey,
    caption,
    title,
    empty,
    footer,
    maxHeight,
    stretch = false,
    stackOnPhone = false,
    sorting: _sorting,
    setSorting: _setSorting,
    filter,
    className,
}: Props<T>) => {
    const [sorting, setSorting] = useControllableState<SortingState>({
        prop: _sorting,
        defaultProp: [],
        onChange: _setSorting,
    })
    const sort = sorting?.[0]
    const sortBy = columns.find(column => column.key === sort?.id)?.sortBy
    const sortedRows =
        sort && sortBy && givenRows
            ? sortRows(givenRows, sortBy, sort.desc)
            : givenRows

    const declaredFill = columns.findIndex(column => column.fill)
    const fill =
        declaredFill >= 0
            ? declaredFill
            : columns.length > 1
              ? columns.length - 1
              : -1

    // One unlabeled column needs no label row: the tray's title already says
    // what these are. Labels start earning their row at two, or with a title.
    const labeled =
        title !== undefined ||
        (columns.length > 1 &&
            columns.some(column => column.header !== undefined))

    const footerStrip = footer && <CardFooter>{footer}</CardFooter>

    const { tableRef, capped } = useCappedRows(stretch, givenRows?.length ?? 0)
    const phoneRef = useRef<HTMLDivElement>(null)
    const isPhone = useMediaQuery('(max-width: 639px)', false, {
        getInitialValueInEffect: false,
    })
    const isStacked = stackOnPhone && isPhone

    const rows = useRowTransition(
        sortedRows,
        sortedRows?.map(row => String(rowKey(row))) ?? null,
        isStacked ? phoneRef : tableRef,
        filter
    )

    const remembered = useListMemory(
        filter ? undefined : givenRows?.length,
        caption
    )
    const placeholders = Math.min(remembered || 3, 20)
    const { widths: columnWidths, phoneRow } = useRowMemory(
        isStacked ? phoneRef : tableRef,
        columns.length + (fill < 0 ? 1 : 0),
        !!rows?.length,
        caption
    )
    // One that was empty last time holds the place of its empty state, unseen,
    // rather than show rows that won't come.
    const isLikelyEmpty = !rows && remembered === 0

    if (empty && (isLikelyEmpty || rows?.length === 0)) {
        return (
            <>
                {title !== undefined && (
                    <CardHeader>
                        <CardTitle>{title}</CardTitle>
                    </CardHeader>
                )}
                <CardContent
                    className={cn(isLikelyEmpty && '*:invisible')}
                    inert={isLikelyEmpty}
                >
                    {empty}
                </CardContent>
                {footerStrip}
            </>
        )
    }

    const sortedBy = (key: string) =>
        sort?.id === key ? (sort.desc ? 'desc' : 'asc') : false

    if (isStacked) {
        return (
            <>
                {title !== undefined && (
                    <CardHeader>
                        <CardTitle>{title}</CardTitle>
                    </CardHeader>
                )}
                <SortMenu
                    sort={sort}
                    onSort={next => setSorting(next ? [next] : [])}
                    columns={columns
                        .filter(column => column.sortBy || column.sortable)
                        .map(column => ({
                            id: column.key,
                            title: column.header,
                        }))}
                />
                {rows ? (
                    <PhoneRows
                        ref={phoneRef}
                        rows={rows}
                        columns={columns}
                        rowKey={rowKey}
                        caption={caption}
                    />
                ) : (
                    <CardContent variant={'rows'}>
                        {Array.from({ length: placeholders }, (_, index) => (
                            <CardRow key={index} style={{ height: phoneRow }}>
                                <Skeleton className={'my-2 h-10 w-full'} />
                            </CardRow>
                        ))}
                    </CardContent>
                )}
                {footerStrip}
            </>
        )
    }

    const width = (index: number) => (index === fill ? 'w-full' : 'w-px')

    return (
        <>
            <Table
                ref={tableRef}
                variant={'tray'}
                // A title row is the tray's 36px title row: 8px above the
                // title rather than the label row's 6px.
                className={cn(
                    title !== undefined && '[&>thead>tr>th]:pt-2',
                    stretch && 'h-full'
                )}
                containerClassName={cn(
                    maxHeight && [
                        'overflow-y-auto overscroll-contain',
                        maxHeight,
                    ],
                    stretch && 'flex-1',
                    className
                )}
            >
                <caption className={'sr-only'}>{caption}</caption>
                {labeled && (
                    <TableHeader>
                        <TableRow>
                            {columns.map((column, index) => (
                                <TableHead
                                    key={column.key}
                                    aria-sort={ariaSort(sortedBy(column.key))}
                                    style={
                                        rows
                                            ? undefined
                                            : { width: columnWidths?.[index] }
                                    }
                                    className={clsx(
                                        width(index),
                                        column.align === 'right' &&
                                            'text-right',
                                        // Sticky labels are glass tinted with
                                        // the tray's gray: at rest they match
                                        // the tray, and rows scrolling under
                                        // them frost instead of showing
                                        // through.
                                        maxHeight &&
                                            'bg-tray/70 sticky top-0 z-10 backdrop-blur-[18px] backdrop-saturate-170',
                                        column.headerClassName
                                    )}
                                >
                                    {index === 0 && title !== undefined ? (
                                        <span
                                            className={
                                                'text-foreground text-sm font-medium'
                                            }
                                        >
                                            {title}
                                        </span>
                                    ) : column.sortBy || column.sortable ? (
                                        <SortButton
                                            sorted={sortedBy(column.key)}
                                            onSort={next =>
                                                setSorting(
                                                    next
                                                        ? [
                                                              {
                                                                  id: column.key,
                                                                  desc:
                                                                      next ===
                                                                      'desc',
                                                              },
                                                          ]
                                                        : []
                                                )
                                            }
                                        >
                                            {column.header}
                                        </SortButton>
                                    ) : (
                                        column.header
                                    )}
                                </TableHead>
                            ))}
                            {fill < 0 && <th className={'w-full'} />}
                        </TableRow>
                    </TableHeader>
                )}
                <TableBody>
                    {!rows &&
                        Array.from({ length: placeholders }, (_, index) => (
                            <TableRow key={index}>
                                {columns.map((column, columnIndex) => (
                                    <TableCell
                                        key={column.key}
                                        className={cn(
                                            width(columnIndex),
                                            column.className
                                        )}
                                        style={
                                            columnWidths && {
                                                width: columnWidths[
                                                    columnIndex
                                                ],
                                                maxWidth: 'none',
                                            }
                                        }
                                    >
                                        <Skeleton
                                            // A percentage asks for no room of
                                            // its own in the column.
                                            className={cn(
                                                'h-5',
                                                columnWidths && 'w-full',
                                                columnIndex === 0
                                                    ? columnWidths
                                                        ? 'max-w-32'
                                                        : 'w-32'
                                                    : column.header ||
                                                        columnIndex <
                                                            columns.length - 1
                                                      ? columnWidths
                                                          ? 'max-w-20'
                                                          : 'w-20'
                                                      : 'ml-auto w-5'
                                            )}
                                        />
                                    </TableCell>
                                ))}
                                {fill < 0 && <td className={'w-full'} />}
                            </TableRow>
                        ))}
                    {rows?.map(row => (
                        <RowNameProvider key={rowKey(row)} value={rowName(row)}>
                            <TableRow>
                                {columns.map((column, index) => (
                                    <TableCell
                                        key={column.key}
                                        className={cn(
                                            width(index),
                                            column.align === 'right' &&
                                                'text-right',
                                            capped && 'h-[4.5rem]',
                                            column.className
                                        )}
                                    >
                                        {column.cell(row)}
                                    </TableCell>
                                ))}
                                {/* Nothing to fill with: an empty cell takes the
                                slack so a one-column table stays a column. */}
                                {fill < 0 && <td className={'w-full'} />}
                            </TableRow>
                        </RowNameProvider>
                    ))}
                    {/* The spare height past the rows' cap: the card goes on
                        under the last row, its edge and corners drawn here.
                        Firefox gives it to the header unless this row asks. */}
                    {capped && (
                        <tr aria-hidden data-slot={'table-filler'}>
                            <td
                                colSpan={columns.length + (fill < 0 ? 1 : 0)}
                                // Its height is what makes Firefox put the
                                // spare height here rather than in the labels.
                                className={'pointer-events-none h-full p-0'}
                            />
                        </tr>
                    )}
                </TableBody>
            </Table>
            {footerStrip}
        </>
    )
}

export default CardTable
