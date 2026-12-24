import {
    RefObject,
    useEffect,
    useLayoutEffect,
    useReducer,
    useRef,
} from 'react'
import { flushSync } from 'react-dom'

import { overlayState, overlaysClosed } from '@/lib/overlays.ts'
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
 * A form that adds or removes a row is usually still closing when the new list
 * arrives. The rows then wait until it is gone. When something stays open,
 * such as a filter menu, they change without moving.
 *
 * Pass `ids` in display order, or null while there is no data.
 */
const useRowTransition = <T>(
    value: T,
    ids: readonly string[] | null,
    scope: RefObject<HTMLElement | null>
): T => {
    const shown = useRef<Shown<T>>({ value, ids })
    const latest = useRef<Shown<T>>(shown.current)
    // The wait for a popup to close, if there is one. Replaced or cleared to
    // cancel it.
    const wait = useRef<symbol | null>(null)
    const [, rerender] = useReducer((count: number) => count + 1, 0)

    const moved = rowsMoved(shown.current.ids, ids)
    const signature = ids?.join('\n') ?? null

    useLayoutEffect(() => {
        latest.current = { value, ids }

        if (!moved) {
            wait.current = null
            shown.current = latest.current
            return
        }

        const apply = () => {
            shown.current = latest.current
            rerender()
        }

        const move = () => {
            const element = scope.current
            const release = () => element?.removeAttribute('data-vt-rows')

            element?.setAttribute('data-vt-rows', '')

            if (!startViewTransition('rows', () => flushSync(apply), release)) {
                release()
                apply()
            }
        }

        if (overlayState() === 'none') {
            wait.current = null
            move()
            return
        }

        if (wait.current) return

        const waiting = Symbol('wait')
        wait.current = waiting

        void overlaysClosed().then(clear => {
            if (wait.current !== waiting) return
            wait.current = null

            if (clear) move()
            else apply()
        })
        // `ids` is rebuilt on every render. `signature` is what changes.
    }, [value, signature])

    useEffect(
        () => () => {
            wait.current = null
        },
        []
    )

    return moved ? shown.current.value : value
}

export default useRowTransition
