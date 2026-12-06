import { RefObject, useLayoutEffect, useReducer, useRef } from 'react'
import { flushSync } from 'react-dom'

import {
    canStartViewTransition,
    startViewTransition,
} from '@/lib/view-transitions.ts'

interface Shown<T> {
    value: T
    ids: readonly string[] | null
}

/**
 * Rows moved when the list of ids changed and at least one row is in both
 * lists. A change with no row in common (another page of results) has nothing
 * to move, and swaps as it always did.
 */
const rowsMoved = (
    previous: readonly string[] | null,
    next: readonly string[] | null
) => {
    if (!previous || !next || !canStartViewTransition()) return false
    if (previous.join('\n') === next.join('\n')) return false

    const kept = new Set(previous)

    return next.some(id => kept.has(id))
}

/**
 * Animates a table's rows to their new places when a sort, filter or search
 * comes back from the server.
 *
 * A view transition needs the rows as they were, then the DOM update, in that
 * order, and the new rows arrive as a prop. So when they would move, this
 * keeps returning the previous `value` for the one render it takes to start
 * the transition, and lets the new one through inside it. `scope` is the
 * element whose rows are named for the transition (`data-vt-rows`).
 *
 * Pass `ids` in display order, or null while there is no data.
 */
const useRowTransition = <T>(
    value: T,
    ids: readonly string[] | null,
    scope: RefObject<HTMLElement | null>
): T => {
    const shown = useRef<Shown<T>>({ value, ids })
    const [, rerender] = useReducer((count: number) => count + 1, 0)

    const moved = rowsMoved(shown.current.ids, ids)
    const signature = ids?.join('\n') ?? null

    useLayoutEffect(() => {
        const next = { value, ids }

        if (!moved) {
            shown.current = next
            return
        }

        const element = scope.current
        const apply = () => {
            shown.current = next
            rerender()
        }
        const release = () => element?.removeAttribute('data-vt-rows')

        element?.setAttribute('data-vt-rows', '')

        if (!startViewTransition('rows', () => flushSync(apply), release)) {
            release()
            apply()
        }
        // `ids` is rebuilt on every render. `signature` is what changes.
    }, [value, signature])

    return moved ? shown.current.value : value
}

export default useRowTransition
