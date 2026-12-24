import { startViewTransition } from '@/lib/view-transitions.ts'

/*
 * How a list's rows change (the CSS half is at the end of app.css).
 *
 * - `glide`: the rows that stay slide to their new places, the others fade.
 * - `fade`: the old rows fade out and the new ones in, in place.
 */
export type RowMotion = 'glide' | 'fade'

/**
 * A longer list fades. Gliding takes a picture of every row, and a hundred of
 * them hold the page up for longer than the motion lasts.
 */
export const GLIDE_LIMIT = 50

const GLIDE = { duration: 300, easing: 'cubic-bezier(0.23, 1, 0.32, 1)' }

const isVisible = (element: Element) => element.getClientRects().length > 0

/** The scroll box of the table in `scope`, unless it's hidden for a phone. */
const tableBox = (scope: HTMLElement) => {
    const body = scope.querySelector('tbody')

    return body && isVisible(body)
        ? body.closest<HTMLElement>('[data-slot=table-container]')
        : null
}

/** A row that glides is drawn over the page, past the edge of its scroll box. */
export const canGlide = (scope: HTMLElement) => {
    const box = tableBox(scope)

    return (
        !box ||
        (box.scrollWidth <= box.clientWidth + 1 &&
            box.scrollHeight <= box.clientHeight + 1)
    )
}

/**
 * A table in a tray has no white card of its own: its cells draw it, and they
 * leave with the rows. This is that card, behind the rows while they move.
 */
const createSheet = (box: HTMLElement) => {
    const sheet = document.createElement('div')
    sheet.className =
        'bg-card border-edge rounded-card pointer-events-none absolute -z-10 border'
    box.style.isolation = 'isolate'
    box.append(sheet)

    const card = box.closest<HTMLElement>('[data-slot=card]')
    const measure = () => ({
        rows: box.querySelector('tbody')?.offsetHeight ?? 0,
        card: card?.offsetHeight ?? 0,
    })
    const place = () => {
        const body = box.querySelector('tbody')
        if (!body) return

        const outer = box.getBoundingClientRect()
        const inner = body.getBoundingClientRect()
        Object.assign(sheet.style, {
            left: `${inner.left - outer.left + box.scrollLeft}px`,
            top: `${inner.top - outer.top + box.scrollTop}px`,
            width: `${inner.width}px`,
            height: `${inner.height}px`,
        })
    }
    const before = measure()
    place()

    return {
        /** Follows the new rows. The card and its tray end where the last row does. */
        follow: (motion: RowMotion) => {
            place()
            if (motion === 'fade') return

            const after = measure()
            sheet.animate(
                [{ height: `${before.rows}px` }, { height: `${after.rows}px` }],
                GLIDE
            )
            card?.animate(
                [
                    { minHeight: `${before.card}px` },
                    { minHeight: `${after.card}px` },
                ],
                GLIDE
            )
        },
        remove: () => {
            sheet.remove()
            box.style.isolation = ''
        },
    }
}

/**
 * Changes the rows in `scope` with a transition. `update` renders the new ones
 * synchronously. Returns whether it could start: the caller then does it.
 */
export const startRowTransition = (
    motion: RowMotion,
    scope: HTMLElement,
    update: () => void
) => {
    const box = tableBox(scope)
    const sheet = box && createSheet(box)
    const mark = motion === 'glide' ? 'data-vt-rows' : 'data-vt-name'
    scope.setAttribute(mark, motion === 'glide' ? '' : 'rows')

    const cleanup = () => {
        sheet?.remove()
        scope.removeAttribute(mark)
    }
    const started = startViewTransition(
        motion === 'glide' ? 'rows' : 'rows-fade',
        () => {
            update()
            sheet?.follow(motion)
            if (motion === 'glide') return

            // Only the old rows are a picture. The new ones are live.
            scope.removeAttribute(mark)
            for (const row of scope.querySelectorAll(
                'tbody, [role="list"] > *'
            )) {
                row.animate([{ opacity: 0 }, { opacity: 1 }], {
                    duration: 130,
                    delay: 20,
                    easing: 'ease-out',
                    fill: 'backwards',
                })
            }
        },
        cleanup
    )
    if (!started) cleanup()

    return !!started
}
