import { lastPressed } from '@/components/ui/Dialog/pressed-trigger.ts'

/*
 * Puts keyboard focus back once every dialog and menu is gone, when nothing
 * else did.
 *
 * A dialog returns focus to what had it when it opened. For one opened from a
 * row's ⋯ menu that is a menu item, which is gone by then, and after a delete
 * the row itself goes a moment later. Focus fell to the page and the next Tab
 * started at the top.
 */

interface Origin {
    element: HTMLElement
    /** The rows around it, and which one it was on. */
    rows: HTMLElement | null
    index: number
}

/** How long after the last popup a deleted row may still go away. */
const WATCH_MS = 5000

const ROW = 'tr, li, [data-slot="table-row"]'

let origin: Origin | null = null
let stopWatching: (() => void) | null = null

const isLost = () =>
    !document.activeElement || document.activeElement === document.body

const canFocus = (element: HTMLElement) =>
    element.isConnected && element.getClientRects().length > 0

/** The same button on the row that took the place of `origin`'s. */
const replacement = ({ element, rows, index }: Origin): HTMLElement | null => {
    if (!rows?.isConnected) return null

    const row = rows.children[Math.min(index, rows.children.length - 1)]
    const popup = element.getAttribute('aria-haspopup')
    const candidates = [
        ...(row?.querySelectorAll<HTMLElement>('a[href], button') ?? []),
    ].filter(canFocus)

    return (
        candidates.find(
            candidate =>
                popup !== null &&
                candidate.getAttribute('aria-haspopup') === popup
        ) ??
        candidates[0] ??
        null
    )
}

const restore = (from: Origin) => {
    if (!isLost()) return

    const target = canFocus(from.element) ? from.element : replacement(from)

    // The place on screen hasn't changed, so the page doesn't move.
    target?.focus({ preventScroll: true })
}

/** Before the first popup takes focus. */
export const rememberFocus = () => {
    stopWatching?.()

    // A mouse press doesn't focus a button in Safari.
    const element = isLost() ? lastPressed() : document.activeElement

    if (!(element instanceof HTMLElement)) return

    const row = element.closest(ROW)
    const rows = row?.parentElement ?? null

    origin = {
        element,
        rows,
        index: row && rows ? [...rows.children].indexOf(row) : -1,
    }
}

/** After the last popup is gone. */
export const returnFocus = () => {
    const from = origin

    if (!from) return

    // The popup's own handling comes first.
    window.setTimeout(() => restore(from))

    if (!from.rows) return

    const observer = new MutationObserver(() => restore(from))
    const timer = window.setTimeout(() => stopWatching?.(), WATCH_MS)

    stopWatching = () => {
        observer.disconnect()
        window.clearTimeout(timer)
        stopWatching = null
    }
    observer.observe(from.rows, { childList: true })
}
