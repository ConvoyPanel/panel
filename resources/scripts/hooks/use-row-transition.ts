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
    GLIDE_LIMIT,
    RowMotion,
    canGlide,
    startRowTransition,
} from '@/lib/row-transitions.ts'
import { canStartViewTransition } from '@/lib/view-transitions.ts'

interface Shown<T> {
    value: T
    ids: readonly string[] | null
    filter: string
}

const rowsChanged = <T>(previous: Shown<T>, next: Shown<T>) =>
    !!previous.ids &&
    !!next.ids &&
    previous.ids.join('\n') !== next.ids.join('\n')

/**
 * Rows glide when a list is sorted, or a record comes or goes. What a search
 * or a filter found is another list, as is another page of it.
 */
const motionOf = <T>(
    previous: Shown<T>,
    next: Shown<T>,
    scope: HTMLElement
): RowMotion => {
    const kept = new Set(previous.ids)
    const glides =
        previous.filter === next.filter &&
        previous.ids!.length <= GLIDE_LIMIT &&
        next.ids!.length <= GLIDE_LIMIT &&
        next.ids!.some(id => kept.has(id)) &&
        canGlide(scope)

    return glides ? 'glide' : 'fade'
}

/**
 * Animates a list's rows when they change: see lib/row-transitions.ts.
 *
 * A view transition needs the rows as they were, then the DOM update, in that
 * order, and the new rows arrive as a prop. So when they changed, this keeps
 * returning the previous `value` for the one render it takes to start the
 * transition, and lets the new one through inside it. `scope` is the element
 * the rows are in.
 *
 * A form that adds or removes a row is usually still closing when the new list
 * arrives. The rows then wait until it is gone. When something stays open,
 * such as a filter menu, they change without moving.
 *
 * Pass `ids` in display order, or null while there is no data. `filter` is the
 * search and filters these rows answer.
 */
const useRowTransition = <T>(
    value: T,
    ids: readonly string[] | null,
    scope: RefObject<HTMLElement | null>,
    filter = ''
): T => {
    const next = { value, ids, filter }
    const shown = useRef<Shown<T>>(next)
    const latest = useRef<Shown<T>>(next)
    // The wait for a popup to close, if there is one. Replaced or cleared to
    // cancel it.
    const wait = useRef<symbol | null>(null)
    const [, rerender] = useReducer((count: number) => count + 1, 0)

    const isHeld = rowsChanged(shown.current, next) && canStartViewTransition()
    const signature = ids?.join('\n') ?? null

    useLayoutEffect(() => {
        latest.current = next

        if (!isHeld) {
            wait.current = null
            shown.current = next
            return
        }

        const apply = () => {
            shown.current = latest.current
            rerender()
        }

        const move = () => {
            const element = scope.current
            const hasStarted =
                !!element &&
                startRowTransition(
                    motionOf(shown.current, latest.current, element),
                    element,
                    () => flushSync(apply)
                )
            if (!hasStarted) apply()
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
    }, [value, signature, filter])

    useEffect(
        () => () => {
            wait.current = null
        },
        []
    )

    return isHeld ? shown.current.value : value
}

export default useRowTransition
