import { CSSProperties, useLayoutEffect, useState } from 'react'

/** The custom properties `.dialog-pinned` in app.css places a dialog by. */
export type PinnedTopStyle = CSSProperties & {
    '--dialog-top': string
    '--dialog-height': string
}

/**
 * In the middle of the window for the height it opened with, and from there
 * down: the top edge stays while the dialog grows or shrinks, unless it would
 * run off the bottom. Stacked on another one, it ends 1rem above that one's
 * bottom edge (`over`) if that is lower than the middle puts it.
 */
const placeTop = (openedHeight: number, height: number, over: string) => `max(
    1rem,
    min(
        max(50dvh - ${openedHeight / 2}px, ${over} - 1rem - ${openedHeight}px),
        100dvh - 1rem - ${height}px
    )
)`

/**
 * A dialog opens in the middle of the window and keeps its top edge from then
 * on, so an error or a notice that arrives late pushes down what is under it
 * instead of moving the whole dialog under the pointer. It only moves up when
 * it would run off the bottom.
 *
 * `over` is the bottom edge of the dialog this one is stacked on, in CSS. `top`
 * and `bottom` are this one's edges, in CSS too, so they follow the window.
 */
export const usePinnedTop = (popup: HTMLElement | null, over = '0px') => {
    const [height, setHeight] = useState(0)
    const [openedHeight, setOpenedHeight] = useState(0)

    useLayoutEffect(() => {
        if (!popup) return

        const opened = popup.offsetHeight

        // Straight to its place: `top` has a transition for the stack, which
        // would slide the dialog in from where it was measured.
        popup.style.transition = 'none'
        popup.style.setProperty('--dialog-height', `${opened}px`)
        popup.style.setProperty('--dialog-top', placeTop(opened, opened, over))
        void popup.offsetTop
        popup.style.transition = ''

        setHeight(opened)
        setOpenedHeight(opened)

        const observer = new ResizeObserver(([entry]) =>
            setHeight(entry.borderBoxSize[0]?.blockSize ?? popup.offsetHeight)
        )
        observer.observe(popup, { box: 'border-box' })

        return () => observer.disconnect()
        // `over` only matters before the first frame; later it is in `top`.
    }, [popup])

    const top = placeTop(openedHeight, height, over)
    const style: PinnedTopStyle = {
        '--dialog-top': top,
        '--dialog-height': `${height}px`,
    }

    return { height, style, top, bottom: `(${top} + ${height}px)` }
}
