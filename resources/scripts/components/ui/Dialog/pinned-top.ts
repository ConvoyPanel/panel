import { CSSProperties, useLayoutEffect, useState } from 'react'

/** The space a dialog leaves above and below it, 1rem. */
const MARGIN = 16

/** The custom properties `.dialog-pinned` in app.css places a dialog by. */
export type PinnedTopStyle = CSSProperties & {
    '--dialog-height': string
    '--dialog-opened-height': string
}

/**
 * A dialog opens in the middle of the window and keeps its top edge from then
 * on, so an error or a notice that arrives late pushes down what is under it
 * instead of moving the whole dialog under the pointer. It only moves up when
 * it would run off the bottom.
 *
 * `bottom` is where it ends, for a dialog stacked behind it.
 */
export const usePinnedTop = (popup: HTMLElement | null) => {
    const [height, setHeight] = useState(0)
    const [openedHeight, setOpenedHeight] = useState(0)

    useLayoutEffect(() => {
        if (!popup) return

        const opened = popup.offsetHeight

        // Straight to its place: `top` has a transition for the stack, which
        // would slide the dialog in from where it was measured.
        popup.style.transition = 'none'
        popup.style.setProperty('--dialog-height', `${opened}px`)
        popup.style.setProperty('--dialog-opened-height', `${opened}px`)
        void popup.offsetTop
        popup.style.transition = ''

        setHeight(opened)
        setOpenedHeight(opened)

        const observer = new ResizeObserver(([entry]) =>
            setHeight(entry.borderBoxSize[0]?.blockSize ?? popup.offsetHeight)
        )
        observer.observe(popup, { box: 'border-box' })

        return () => observer.disconnect()
    }, [popup])

    const style: PinnedTopStyle = {
        '--dialog-height': `${height}px`,
        '--dialog-opened-height': `${openedHeight}px`,
    }

    const bottom = () => {
        const { innerHeight } = window
        const top = Math.max(
            MARGIN,
            Math.min(
                (innerHeight - openedHeight) / 2,
                innerHeight - MARGIN - height
            )
        )

        return top + height
    }

    return { height, style, bottom }
}
