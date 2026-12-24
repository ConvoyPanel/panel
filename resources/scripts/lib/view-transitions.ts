import { QueryClient } from '@tanstack/react-query'
import { AnyRouter } from '@tanstack/react-router'

import { overlayState } from '@/lib/overlays.ts'

import useSidebarStore from '@/components/ui/Navigation/Sidebar/use-sidebar-store.ts'

/*
 * View transitions (the CSS half is at the end of app.css).
 *
 * Every transition puts its kind on <html data-vt>, which is what the CSS
 * selects on, and names the elements that take part with `data-vt-name`. The
 * names are set here, right before each snapshot, and never in a stylesheet:
 * two elements sharing a `view-transition-name` cancel the whole transition,
 * and picking the elements at the last moment is what guarantees one of each.
 *
 * The window itself is not part of a route change. Only the page being left
 * is a picture, held where it was scrolled to, and it goes away over the new
 * page, which is live from the start. So the sidebar takes clicks while a page
 * comes in, and nothing in it is drawn twice.
 *
 * Route changes:
 * - `expand`: the link that was clicked is the first link of a table row. The
 *   row grows into the page it opens.
 * - `collapse`: the page being left is the one a row of the new page opens.
 *   The page shrinks back into that row.
 * - `fade`: everything else. The old page fades out and the new one in, in
 *   place. When both are tabs of the tab bar that is on screen, only what is
 *   under the bar does.
 *
 * A back or forward swipe gets none of them: the browser has already slid the
 * other page in (see `installRouteTransitions`).
 *
 * `rows`, `rows-fade` and `theme` are started by `startViewTransition` below.
 *
 * Neither rows nor a page moves while a dialog, sheet, drawer or menu is on
 * screen, its closing included: the named elements are painted above the rest
 * of the page, so they would cover it. A page then just replaces the other
 * one, and rows wait for the popup (`use-row-transition`).
 */

export type RouteTransition = 'fade' | 'expand' | 'collapse'
export type StateTransition = 'rows' | 'rows-fade' | 'theme'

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
// The browser is taking the pictures: nothing is painted, and every click goes
// to <html>, wherever it lands.
let holding = false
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
    holding = false
    clearNames()
    delete root.dataset.vt
}

/**
 * The sidebar's highlight is on its way when a page change starts. Its clock
 * runs on while nothing is painted, so without this it would skip ahead.
 */
const holdHighlight = () => {
    const moves = document
        .getAnimations()
        .filter(
            ({ effect }) =>
                effect instanceof KeyframeEffect &&
                effect.target?.matches('[data-nav-highlight]')
        )
    moves.forEach(move => move.pause())

    return () => moves.forEach(move => move.play())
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
    holding = true

    const release = holdHighlight()
    const shown = () => {
        release()
        if (active === transition) holding = false
    }

    const done = () => {
        // A newer transition has already cleaned up after this one.
        if (active === transition) finishActive()
    }
    transition.finished.then(done, done)
    // `ready` rejects when the transition is skipped. The update still ran.
    transition.ready.then(shown, shown)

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
    if (kind !== 'theme' && overlayState() !== 'none') return null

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

/** Brings in what a page change put on screen, after the old page's picture. */
const fadeIn = (element: Element | null, delay = 50) =>
    element?.animate([{ opacity: 0 }, { opacity: 1 }], {
        duration: 100,
        delay,
        easing: 'ease-out',
        fill: 'backwards',
    })

interface MenuLink {
    path: string
    box: DOMRect
}

const menuLinks = (): MenuLink[] =>
    [...document.querySelectorAll<HTMLAnchorElement>('[data-main-nav] a[href]')]
        .filter(isVisible)
        .map(link => ({
            path: pathOf(link),
            box: link.getBoundingClientRect(),
        }))

const linkAt = (links: MenuLink[], { clientX, clientY }: MouseEvent) =>
    links.find(
        ({ box }) =>
            clientX >= box.left &&
            clientX < box.right &&
            clientY >= box.top &&
            clientY < box.bottom
    )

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

/** Marks the clicked row at once: its page may take a moment to load. */
const markOpening = (row: Element | null) => {
    document
        .querySelectorAll('[data-row-opening]')
        .forEach(marked => marked.removeAttribute('data-row-opening'))
    row?.setAttribute('data-row-opening', '')
}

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

/** The collapsed sidebar is over the page, or a click on it is opening it. */
const isRailOpen = () => {
    const { collapsed, railHovered } = useSidebarStore.getState()

    return (
        collapsed &&
        (railHovered || !!document.querySelector('[data-main-nav]:hover'))
    )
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
    // The sidebar as it was when the running page change started.
    let menu: MenuLink[] = []

    router.history.subscribe(({ action }: { action: { type: string } }) => {
        if (action.type === 'PUSH' || action.type === 'REPLACE') swiped = false
    })

    document.addEventListener(
        'click',
        event => {
            if (holding && event.target === root) {
                const link = linkAt(menu, event)
                const go = () => void router.navigate({ to: link?.path })
                if (link) active?.ready.then(go, go)
                return
            }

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
        if (!event.pathChanged) return

        leaving = true
        markOpening(clicked && expandSource(clicked, event.toLocation.pathname))
    })
    router.subscribe('onResolved', () => {
        leaving = false
        markOpening(null)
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

        // The collapsed sidebar is open over the page. A picture of the page
        // would cover it, so the new page only fades in.
        if (isRailOpen()) {
            queueMicrotask(async () => {
                await commit()
                fadeIn(document.querySelector('main'), 0)
            })
            return
        }

        menu = menuLinks()

        const panel = tabPanel(from, to)
        if (panel) {
            name(panel, 'page')
            run('fade', async () => {
                await commit()
                await settled(queryClient)
                clearNames()
                fadeIn(panel)
            })
            activeRoute = to
            return
        }

        const source = click ? expandSource(click, to) : null

        name(document.querySelector('[data-vt-column]'), 'column')
        name(source ?? document.querySelector('main'), 'page')

        run(source ? 'expand' : 'fade', async () => {
            await commit()
            await settled(queryClient)

            clearNames()

            const main = document.querySelector('main')
            const target = source ? null : collapseTarget(from)

            if (source) name(main, 'page')
            else if (target) {
                root.dataset.vt = 'collapse'
                name(target, 'page')
            } else fadeIn(main)
        })
        activeRoute = to
    }
}
