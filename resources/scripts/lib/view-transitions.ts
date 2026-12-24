import { QueryClient } from '@tanstack/react-query'
import { AnyRouter } from '@tanstack/react-router'

import { overlayState } from '@/lib/overlays.ts'

/*
 * View transitions (the CSS half is at the end of app.css).
 *
 * Every transition puts its kind on <html data-vt>, which is what the CSS
 * selects on, and names the elements that take part with `data-vt-name`. The
 * names are set here, right before each snapshot, and never in a stylesheet:
 * two elements sharing a `view-transition-name` cancel the whole transition,
 * and picking the elements at the last moment is what guarantees one of each.
 *
 * Route changes:
 * - `slide-fwd` / `slide-back`: both pages are links in the sidebar that is on
 *   screen. The page column follows the direction the highlight travels.
 * - `expand`: the link that was clicked is the first link of a table row. The
 *   row grows into the page it opens.
 * - `collapse`: the page being left is the one a row of the new page opens.
 *   The page shrinks back into that row.
 * - `tab`: both pages are tabs of the tab bar that is on screen. Only what is
 *   under the bar changes; the bar, the heading and the sidebar hold still.
 * - `rise`: everything else.
 *
 * A back or forward swipe gets none of them: the browser has already slid the
 * other page in (see `installRouteTransitions`).
 *
 * `rows` and `theme` are started by `startViewTransition` below.
 *
 * Neither rows nor a page moves while a dialog, sheet, drawer or menu is on
 * screen, its closing included: the named elements are painted above the
 * snapshot that holds the popup, so they would cover it. A page then just
 * replaces the other one, and rows wait for the popup (`use-row-transition`).
 */

export type RouteTransition =
    | 'slide-fwd'
    | 'slide-back'
    | 'rise'
    | 'expand'
    | 'collapse'
    | 'tab'
export type StateTransition = 'rows' | 'theme'

/**
 * How long a route change may wait for the new page's first queries before it
 * animates. Short enough not to be felt as a delay on the click. The pages
 * start those queries when their link is hovered (lib/prefetch.ts), so the
 * data is usually there already and this only covers a request that is about
 * to land: the page is then revealed with its rows instead of its skeleton.
 */
const SETTLE_LIMIT_MS = 100

const ROW_SELECTOR = 'tbody > tr, [role="list"] > *'

const root = document.documentElement
const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)')
const touchScreen = window.matchMedia('(pointer: coarse)')

let active: ViewTransition | null = null
let activeCleanup: (() => void) | null = null
// The page a running route transition is opening.
let activeRoute: string | null = null
// A navigation to another page has started and has not resolved.
let leaving = false

export const canViewTransition = () =>
    typeof document.startViewTransition === 'function' &&
    !reducedMotion.matches &&
    document.visibilityState === 'visible'

const clearNames = () => {
    document
        .querySelectorAll('[data-vt-name]')
        .forEach(element => element.removeAttribute('data-vt-name'))
}

/** Ends the running transition and removes everything it left on the DOM. */
const finishActive = () => {
    active?.skipTransition()
    activeCleanup?.()
    active = null
    activeCleanup = null
    activeRoute = null
    clearNames()
    delete root.dataset.vt
}

const run = (
    kind: RouteTransition | StateTransition,
    update: () => void | Promise<void>,
    cleanup?: () => void
) => {
    root.dataset.vt = kind

    const transition = document.startViewTransition(update)
    active = transition
    activeCleanup = cleanup ?? null

    const done = () => {
        // A newer transition has already cleaned up after this one.
        if (active === transition) finishActive()
    }
    transition.finished.then(done, done)
    // `ready` rejects when the transition is skipped. The update still ran.
    transition.ready.catch(() => {})

    return transition
}

/**
 * Whether `startViewTransition` would start one now. Not while another
 * transition runs, and not while the page is being left: a list that re-sorts
 * because its search params went with the navigation is not worth animating.
 */
export const canStartViewTransition = () =>
    canViewTransition() && !active && !leaving

/**
 * Wraps a synchronous DOM update (a `flushSync` render) in a view transition.
 * Returns null without calling `update` when it cannot start one: the caller
 * then applies the update itself.
 */
export const startViewTransition = (
    kind: StateTransition,
    update: () => void,
    cleanup?: () => void
) => {
    if (!canStartViewTransition()) return null
    // A theme change names nothing, so the menu it was picked in is part of it.
    if (kind === 'rows' && overlayState() !== 'none') return null

    return run(kind, update, cleanup)
}

/*
 * The last history entry change was a back or forward swipe that the browser
 * animated itself. iOS slides a screenshot of the other page in under the
 * finger and only fires popstate once it is let go. A transition started then
 * would snapshot the page that was just swiped away, put it back on screen and
 * animate out of it a second time.
 *
 * `hasUAVisualTransition` says whether the browser animated. On a touch screen
 * it is not asked: back and forward there are usually a swipe, and not every
 * browser that animates one reports it.
 *
 * Added as this file loads, before the router exists: listeners on the window
 * run in the order they were added, capture or not, and the router starts the
 * navigation in its own.
 */
let swiped = false

window.addEventListener('popstate', event => {
    swiped =
        touchScreen.matches ||
        ('hasUAVisualTransition' in event && event.hasUAVisualTransition)
})

const isVisible = (element: Element) => element.getClientRects().length > 0

const pathOf = (anchor: HTMLAnchorElement) => new URL(anchor.href).pathname

/** `path` is `base` or a page under it. */
const isWithin = (path: string, base: string) =>
    base !== '/' && (path === base || path.startsWith(`${base}/`))

const name = (element: Element | null | undefined, value: string) =>
    element?.setAttribute('data-vt-name', value)

/** The sidebar's active slab, if exactly one is on screen. */
const nameHighlight = () => {
    const highlights = [
        ...document.querySelectorAll('[data-nav-highlight]'),
    ].filter(isVisible)

    if (highlights.length === 1) name(highlights[0], 'nav-highlight')
}

/**
 * Which way the sidebar highlight will travel, when the page being left and
 * the page being opened are both links of the sidebar on screen. A page
 * belongs to the link with the longest path it sits under.
 */
const slideDirection = (from: string, to: string): RouteTransition | null => {
    const paths = [
        ...document.querySelectorAll<HTMLAnchorElement>(
            '[data-main-nav] a[href]'
        ),
    ]
        .filter(isVisible)
        .map(pathOf)

    const indexOf = (page: string) => {
        let best = -1
        paths.forEach((path, index) => {
            const matches =
                path === page || (path !== '/' && page.startsWith(`${path}/`))
            if (matches && (best < 0 || path.length > paths[best].length)) {
                best = index
            }
        })

        return best
    }

    const source = indexOf(from)
    const target = indexOf(to)

    if (source < 0 || target < 0 || source === target) return null

    return target > source ? 'slide-fwd' : 'slide-back'
}

/**
 * The panel under a bar of tabs that are links (`data-vt-tab-panel`), when the
 * page being left and the page being opened are two of its tabs. The panel
 * belongs to the layout around both pages, so it outlives the change.
 */
const tabPanel = (from: string, to: string) => {
    const paths = [
        ...document.querySelectorAll<HTMLAnchorElement>(
            'main a[role="tab"][href]'
        ),
    ].map(pathOf)
    const isTab = (page: string) => paths.some(path => isWithin(page, path))

    return isTab(from) && isTab(to)
        ? document.querySelector('main [data-vt-tab-panel]')
        : null
}

interface RowClick {
    row: Element
    path: string
}

/**
 * A click on the first link of a table row, read at the click itself. By the
 * time the route commits the link may be a different element: a table whose
 * columns are declared inside its component remounts every cell when it
 * re-renders. The row is keyed by its record, so the row is what is kept.
 */
const rowClick = (target: EventTarget | null): RowClick | null => {
    if (!(target instanceof Element)) return null

    const anchor = target.closest<HTMLAnchorElement>('a[href]')
    const row = anchor?.closest(ROW_SELECTOR)

    if (!anchor || !row || row.querySelector('a[href]') !== anchor) return null

    return { row, path: pathOf(anchor) }
}

/** The row a click came from, when that click is what opens `to`. */
const expandSource = (click: RowClick, to: string) =>
    click.row.isConnected &&
    document.querySelector('main')?.contains(click.row) &&
    (to === click.path || isWithin(to, click.path))
        ? click.row
        : null

/** The row of the new page that opens the page being left, if it is in view. */
const collapseTarget = (from: string) => {
    const rows = document.querySelector('main')?.querySelectorAll(ROW_SELECTOR)

    for (const row of rows ?? []) {
        const anchor = row.querySelector<HTMLAnchorElement>('a[href]')
        if (!anchor || !isWithin(from, pathOf(anchor))) continue

        const box = row.getBoundingClientRect()
        if (box.height > 0 && box.bottom > 0 && box.top < window.innerHeight) {
            return row
        }
    }

    return null
}

const wait = (ms: number) => new Promise(resolve => setTimeout(resolve, ms))

/**
 * Resolves once the queries the new page mounted with have their first data,
 * or after SETTLE_LIMIT_MS. Timers rather than animation frames: the browser
 * runs no frames while a transition's update is pending.
 */
const settled = async (queryClient: QueryClient) => {
    const deadline = performance.now() + SETTLE_LIMIT_MS
    const loading = () =>
        queryClient.isFetching({
            predicate: query =>
                query.state.status === 'pending' &&
                query.getObserversCount() > 0,
        }) > 0

    // Twice in a row, so a query started by a component that only mounts once
    // its parent has data is waited for too.
    let quiet = 0
    await wait(0)
    while (performance.now() < deadline) {
        quiet = loading() ? 0 : quiet + 1
        if (quiet === 2) return
        await wait(8)
    }
}

/** Screens that are a live canvas: a snapshot would freeze them. */
const isLive = (path: string) => path.endsWith('/console')

/**
 * Runs every route change as a view transition, by standing in for the
 * router's own `startViewTransition`. The router calls it with the function
 * that commits the new matches; `defaultViewTransition` is not involved, and
 * neither are transition types, so this behaves the same in every browser
 * that has the API at all.
 */
export const installRouteTransitions = (
    router: AnyRouter,
    queryClient: QueryClient
) => {
    let clicked: RowClick | null = null

    router.history.subscribe(({ action }: { action: { type: string } }) => {
        if (action.type === 'PUSH' || action.type === 'REPLACE') swiped = false
    })

    document.addEventListener(
        'click',
        event => {
            // A click that opens the link somewhere else navigates nothing here.
            const opensHere =
                event.button === 0 &&
                !event.metaKey &&
                !event.ctrlKey &&
                !event.shiftKey &&
                !event.altKey

            clicked = opensHere ? rowClick(event.target) : null
        },
        true
    )

    router.subscribe('onBeforeLoad', event => {
        if (event.pathChanged) leaving = true
    })
    router.subscribe('onResolved', () => {
        leaving = false
    })

    router.startViewTransition = commit => {
        const from = router.state.resolvedLocation?.pathname
        const to = router.latestLocation.pathname
        const click = clicked
        clicked = null

        // A swipe has already shown the page it lands on. Commit straight to
        // it, and cut short a transition that was still running when the
        // swipe began.
        if (swiped) {
            finishActive()
            void commit()
            return
        }

        // Not on the first load, and not when only the search changed: paging,
        // sorting and searching a table are navigations too.
        if (
            !canViewTransition() ||
            !from ||
            from === to ||
            isLive(from) ||
            isLive(to)
        ) {
            void commit()
            return
        }

        if (overlayState() !== 'none') {
            finishActive()
            void commit()
            return
        }

        // The router can commit the same page more than once (the list being
        // left drops its search params on the way out, which is a load of its
        // own). The transition that is already opening this page shows it.
        if (active && activeRoute === to) {
            void commit()
            return
        }

        finishActive()

        const panel = tabPanel(from, to)
        if (panel) {
            name(panel, 'page')
            run('tab', async () => {
                await commit()
                await settled(queryClient)
            })
            activeRoute = to
            return
        }

        const source = click ? expandSource(click, to) : null
        const kind = source ? 'expand' : (slideDirection(from, to) ?? 'rise')

        name(source ?? document.querySelector('main'), 'page')
        nameHighlight()

        run(kind, async () => {
            await commit()
            await settled(queryClient)

            clearNames()

            const target = source ? null : collapseTarget(from)
            if (target) root.dataset.vt = 'collapse'

            name(target ?? document.querySelector('main'), 'page')
            nameHighlight()
        })
        activeRoute = to
    }
}
