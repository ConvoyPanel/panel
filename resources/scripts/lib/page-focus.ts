import { AnyRouter } from '@tanstack/react-router'

import { overlayState, overlaysClosed } from '@/lib/overlays.ts'

/*
 * Where keyboard focus goes when the page changes. The browser does this for a
 * document it loads. A page that is only swapped leaves focus on the link that
 * was used, or on nothing at all when that link went with the page, and a
 * screen reader says nothing.
 *
 * It goes to the new page's title, so the title is read out and Tab carries on
 * from there. After Back it goes to the row that was open.
 */

/** How long a page may take to show a title that depends on its data. */
const TITLE_LIMIT_MS = 5000

const isVisible = (element: Element) => element.getClientRects().length > 0

/** The first link of the row that opens `from`, on a page that lists it. */
const rowLink = (from: string) => {
    const rows =
        document
            .querySelector('main')
            ?.querySelectorAll('tbody > tr, [role="list"] > *') ?? []

    for (const row of rows) {
        const link = row.querySelector<HTMLAnchorElement>('a[href]')
        if (!link || !isVisible(link)) continue

        const path = new URL(link.href).pathname
        if (from === path || from.startsWith(`${path}/`)) return link
    }

    return null
}

const pageTitle = () => {
    const scope = document.querySelector('main') ?? document
    const title = [...scope.querySelectorAll('h1')].find(isVisible)

    // Focusable, but not a stop for Tab.
    if (title) title.tabIndex = -1

    return title
}

/** A tab stays on screen over the page it opens, and a page may focus a field. */
const keepsFocus = (element: Element | null) =>
    !!element?.matches(
        '[role="tab"], main input, main textarea, main [role="combobox"]'
    )

export const installPageFocus = (router: AnyRouter) => {
    let isBack = false
    let usesKeyboard = false
    let stop: (() => void) | null = null

    router.history.subscribe(({ action }: { action: { type: string } }) => {
        isBack = action.type === 'BACK' || action.type === 'GO'
    })
    document.addEventListener('keydown', () => (usesKeyboard = true), true)
    document.addEventListener('pointerdown', () => (usesKeyboard = false), true)

    router.subscribe('onRendered', ({ fromLocation, toLocation }) => {
        const from = fromLocation?.pathname
        const to = toLocation.pathname

        // Not when only the search changed: that is a list being searched,
        // sorted or paged.
        if (!from || from === to) return

        stop?.()

        const back = isBack
        const move = () => {
            // With a mouse the row would get a focus ring out of nowhere.
            const row = back && usesKeyboard ? rowLink(from) : null
            const target = row ?? pageTitle()
            // The scroll position is the router's.
            target?.focus({ preventScroll: true })

            return !!target
        }

        const start = () => {
            const before = document.activeElement
            if (keepsFocus(before) || move()) return

            const observer = new MutationObserver(() => {
                if (document.activeElement !== before || move()) stop?.()
            })
            const timer = setTimeout(() => stop?.(), TITLE_LIMIT_MS)

            stop = () => {
                observer.disconnect()
                clearTimeout(timer)
                stop = null
            }
            observer.observe(document.getElementById('root')!, {
                childList: true,
                subtree: true,
            })
        }

        if (overlayState() === 'none') return start()

        // The menu or dialog the page was opened from gives focus back as it
        // closes.
        void overlaysClosed().then(clear => {
            if (!clear) return

            requestAnimationFrame(() => {
                if (router.state.location.pathname === to) start()
            })
        })
    })
}
