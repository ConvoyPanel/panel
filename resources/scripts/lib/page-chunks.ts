import { AnyRouter } from '@tanstack/react-router'

/*
 * Pages are loaded on demand, one script (and sometimes a stylesheet) each. An
 * upgrade replaces every one of those files, so a tab that was open during it
 * asks for files that are gone.
 */

const messages = [
    // Chrome, Firefox and Safari, for a script.
    'Failed to fetch dynamically imported module',
    'error loading dynamically imported module',
    'Importing a module script failed',
    // Vite, for a stylesheet.
    'Unable to preload CSS',
]

/** Whether part of the panel itself didn't load, rather than its data. */
export const isChunkError = (error: unknown): boolean => {
    const message = (error as Error | null)?.message

    return (
        typeof message === 'string' &&
        messages.some(start => message.startsWith(start))
    )
}

/**
 * Turns a page whose script didn't load into a page that throws the reason, so
 * it reaches the route's error page and the layout around it stays.
 *
 * The router can't do this by itself: it keeps the rejected promise, loads the
 * same route once more to look for an error component, fails again and leaves
 * the page pending with nothing to render, which takes the whole app down.
 * Hovering a link loads its page too, so nothing may happen until the page
 * renders.
 */
export const guardPageChunks = (router: AnyRouter) => {
    for (const route of Object.values<any>(router.routesById)) {
        const load = route.lazyFn
        if (!load) continue

        route.lazyFn = () =>
            load().catch((error: unknown) => {
                // Asked for again the next time the page is hovered or opened.
                setTimeout(() => {
                    route._lazyLoaded = false
                })

                return {
                    options: {
                        component: () => {
                            throw error
                        },
                    },
                }
            })
    }
}

const RELOAD_KEY = 'page-reload'
const RELOAD_WINDOW_MS = 60_000

/**
 * Notes that this address is about to be reloaded for its new files. False
 * when it already was a moment ago, or when that can't be remembered: the
 * reload didn't help, and another one would loop.
 */
export const claimReload = (): boolean => {
    const href = window.location.href

    try {
        const last = JSON.parse(sessionStorage.getItem(RELOAD_KEY) ?? 'null')
        if (last?.href === href && Date.now() - last.at < RELOAD_WINDOW_MS) {
            return false
        }

        sessionStorage.setItem(
            RELOAD_KEY,
            JSON.stringify({ href, at: Date.now() })
        )

        return true
    } catch {
        return false
    }
}

/** Whether the panel answers at this address, so a reload would show a page. */
export const isPanelReachable = async (): Promise<boolean> => {
    if (!navigator.onLine) return false

    try {
        const response = await fetch(window.location.href, {
            method: 'HEAD',
            cache: 'no-store',
        })

        return response.ok
    } catch {
        return false
    }
}
