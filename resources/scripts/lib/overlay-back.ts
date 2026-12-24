import type { AnyRouter, RouterHistory } from '@tanstack/react-router'
import { useLayoutEffect, useRef } from 'react'

/*
 * On a phone, Back closes the dialog, sheet or menu on screen and leaves the
 * page alone. Every open overlay has a history entry of its own on top of the
 * page's, with the page's URL and state, for Back to take away.
 *
 * The router never hears of these entries: they are pushed past the
 * `pushState` it patches, and a `popstate` between them is stopped before it
 * gets there.
 */

/** On an entry of an overlay: how many of them are above the page's. */
const DEPTH = '__overlayDepth'

/**
 * Entries aren't taken away right after an overlay closes: a menu entry that
 * opens a dialog closes the menu first, and the dialog takes over its entry.
 */
const REMOVE_AFTER_MS = 100

interface Overlay {
    close: () => void
}

const overlays: Overlay[] = []

let router: AnyRouter | null = null
/** Our entries on top of the page's. */
let depth = 0
/** Set while entries are being taken away, until the browser has done it. */
let removal: Promise<void> | null = null
let removed: (() => void) | null = null
let timer: number | undefined
let scheduled = false
/** Set from when the browser is told to open another document. */
let leaving = false
/** The browser's scroll handling on the page's own entry. */
let scrolling: ScrollRestoration = 'auto'

const depthOf = (state: unknown): number => {
    const value = (state as Record<string, unknown> | null)?.[DEPTH]

    return typeof value === 'number' ? value : 0
}

const withDepth = (state: object | null, value: number) => {
    const { [DEPTH]: _, ...rest } = (state ?? {}) as Record<string, unknown>

    return value > 0 ? { ...rest, [DEPTH]: value } : rest
}

const href = ({ pathname, search, hash }: Location) =>
    `${pathname}${search}${hash}`

const isPhone = () => window.matchMedia('(max-width: 767px)').matches

/**
 * Whether the browser is on the page the router shows. It isn't while the
 * router asks about unsaved changes: Back has moved the browser already.
 */
const isOnPage = () =>
    router?.history.location.pathname === window.location.pathname

/** Takes entries away until `target` are left, and resolves once they are. */
const removeTo = (target: number): Promise<void> => {
    if (removal) return removal
    if (depth <= target) return Promise.resolve()

    removal = new Promise<void>(resolve => {
        removed = resolve
    }).finally(() => {
        removal = null
        removed = null
        schedule()
    })
    window.history.go(target - depth)

    return removal
}

/** Brings the entries in line with the overlays on screen. */
const sync = () => {
    scheduled = false
    window.clearTimeout(timer)

    if (!router || removal || leaving) return

    // The router may have put a page on top of our entries.
    depth = depthOf(window.history.state)

    if (overlays.length > depth && isPhone() && isOnPage()) {
        if (depth === 0) {
            // Or the browser puts the page back to where it was scrolled when
            // the overlay opened.
            scrolling = window.history.scrollRestoration
            window.history.scrollRestoration = 'manual'
        }

        while (depth < overlays.length) {
            depth += 1
            History.prototype.pushState.call(
                window.history,
                withDepth(window.history.state, depth),
                ''
            )
        }
    } else if (overlays.length < depth && isOnPage()) {
        timer = window.setTimeout(() => {
            depth = depthOf(window.history.state)
            if (isOnPage()) void removeTo(overlays.length)
        }, REMOVE_AFTER_MS)
    }
}

const schedule = () => {
    if (scheduled) return

    scheduled = true
    // Not a microtask: the router writes to the browser's history in one.
    window.setTimeout(sync)
}

/** Takes away every entry, for the router to go on from the page's own. */
const removeAll = async () => {
    while (removal || depth > 0) await removeTo(0)
}

const onPopState = (event: PopStateEvent) => {
    if (!router) return

    const before = depth
    const now = depthOf(event.state)

    // Another page, or this one without any entry of ours involved. If it
    // landed on an entry an overlay left behind, `sync` takes that away.
    if (!isOnPage() || (before === 0 && now === 0)) {
        depth = now

        return
    }

    event.stopImmediatePropagation()
    depth = now
    if (depth === 0) window.history.scrollRestoration = scrolling

    // A list's search or sort may have changed since the entry below was
    // added; that entry has to keep them.
    const { location } = router.history

    if (href(window.location) !== location.href) {
        History.prototype.replaceState.call(
            window.history,
            withDepth(location.state, now),
            '',
            router.history.createHref(location.href)
        )
    }

    if (removed) {
        removed()

        return
    }

    const closing = overlays.slice(now)

    // Pressed right after the overlay was closed by hand, before its entry was
    // taken away: the press was for the page.
    if (closing.length === 0 && now === 0 && before > 0) {
        window.history.back()

        return
    }

    for (const overlay of closing.reverse()) overlay.close()

    // One that stays (a confirmation whose action is running) gets its entry
    // back, and one that closes needs a moment to say so.
    window.clearTimeout(timer)
    timer = window.setTimeout(sync, REMOVE_AFTER_MS)
}

/**
 * Opens another document: a sign-in link, or an OAuth provider. Use it instead
 * of `window.location` wherever a dialog may be on screen. The dialog closes
 * while the browser waits for the answer, and taking its entry away then would
 * call the navigation off.
 */
export const leaveTo = async (url: string) => {
    await removeAll()
    leaving = true
    window.location.assign(url)
}

/** Call once with the router, right after it is created. */
export const installOverlayBack = (instance: AnyRouter) => {
    router = instance
    depth = depthOf(window.history.state)

    const history: RouterHistory = instance.history
    const { push, replace } = history

    // Capture, so it runs before the router's own listener.
    window.addEventListener('popstate', onPopState, { capture: true })

    // A page opened from an overlay goes on top of the page, not on top of
    // the overlay's entry, or Back would need a second press there.
    history.push = (...args) => {
        if (depth === 0 && !removal) push(...args)
        else void removeAll().then(() => push(...args))
    }
    // A list that writes its search to the URL from a menu keeps the entry.
    history.replace = (path, state, options) => {
        const { pathname } = new URL(path, window.location.href)

        if (depth === 0 || pathname === window.location.pathname) {
            replace(path, withDepth(state ?? null, depth), options)
        } else {
            void removeAll().then(() => replace(path, state, options))
        }
    }

    // Back to this page as it was left, from the browser's memory.
    window.addEventListener('pageshow', () => {
        leaving = false
        schedule()
    })
    history.subscribe(schedule)
    // A page reloaded with a dialog open starts without the dialog.
    schedule()
}

/** Has Back close this overlay while it is `open`, on a phone. */
export const useOverlayBack = (open: boolean, close: () => void) => {
    const closeRef = useRef(close)

    useLayoutEffect(() => {
        closeRef.current = close
    })

    useLayoutEffect(() => {
        if (!open) return

        const overlay = { close: () => closeRef.current() }

        overlays.push(overlay)
        schedule()

        return () => {
            overlays.splice(overlays.indexOf(overlay), 1)
            schedule()
        }
    }, [open])
}
