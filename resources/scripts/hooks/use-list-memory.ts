import { useMatch } from '@tanstack/react-router'
import { type RefObject, useEffect, useMemo } from 'react'
import { create } from 'zustand'
import { persist } from 'zustand/middleware'

/** Lists of records that are gone would pile up otherwise. */
const LIMIT = 200

interface Shape {
    /** How many records it had. */
    count?: number
    /** How wide its columns were, in pixels. */
    widths?: number[]
    /** How tall its first row was on a phone, where a record is a few lines. */
    phoneRow?: number
}

interface ListMemory {
    /** What each list looked like the last time, the latest list last. */
    lists: Record<string, Shape>
    remember: (list: string, shape: Shape) => void
}

const useStore = create(
    persist<ListMemory>(
        set => ({
            lists: {},
            remember: (list, shape) =>
                set(({ lists: { [list]: known, ...lists } }) => ({
                    lists: Object.fromEntries(
                        [
                            ...Object.entries(lists),
                            [list, { ...known, ...shape }] as const,
                        ].slice(-LIMIT)
                    ),
                })),
        }),
        {
            name: 'list-memory',
            // @ts-expect-error only the shapes are kept
            partialize: ({ lists }) => ({ lists }),
        }
    )
)

const useListKey = (name?: string) => {
    // Not the location: that is the next page's while this one is being left.
    const path = useMatch({ strict: false, select: match => match.pathname })

    return name ? `${path}#${name}` : path
}

const useRemembered = (list: string): Shape =>
    useMemo(() => useStore.getState().lists[list] ?? {}, [list])

/**
 * How many records a list had the last time it was open on this device, so
 * what stands in for it while it loads is as tall as what comes, or isn't
 * there for one that was empty. Pass the count to keep it for next time.
 *
 * `name` tells the lists of one page apart.
 */
const useListMemory = (count?: number, name?: string) => {
    const list = useListKey(name)
    const remembered = useRemembered(list)

    useEffect(() => {
        const { lists, remember } = useStore.getState()

        if (count !== undefined && lists[list]?.count !== count)
            remember(list, { count })
    }, [count, list])

    return remembered.count
}

/**
 * How wide a table's columns were the last time it had rows, and how tall a row
 * on a phone, so nothing moves when the rows take the place of the gray ones.
 * The widths are undefined when it had another number of columns then.
 */
export const useRowMemory = (
    scope: RefObject<HTMLElement | null>,
    columnCount: number,
    hasRows: boolean,
    name?: string
) => {
    const list = useListKey(name)
    const { widths, phoneRow } = useRemembered(list)

    useEffect(() => {
        if (!hasRows) return

        const { lists, remember } = useStore.getState()
        const known = lists[list]
        const first = (selector: string) => {
            const row = scope.current?.querySelector(selector)

            return row && row.getClientRects().length > 0 ? row : null
        }

        const row = first('tbody > tr')
        const measured = [...(row?.children ?? [])].map(
            cell => Math.round(cell.getBoundingClientRect().width * 100) / 100
        )
        if (row && known?.widths?.join() !== measured.join())
            remember(list, { widths: measured })

        const height = first('[role=listitem]')?.getBoundingClientRect().height
        if (height && known?.phoneRow !== height)
            remember(list, { phoneRow: height })
    }, [scope, columnCount, hasRows, list])

    return {
        widths: widths?.length === columnCount ? widths : undefined,
        phoneRow,
    }
}

export default useListMemory
