import type RFB from '@novnc/novnc'
import { type RefObject, useEffect } from 'react'

/** The scale from which a guest's pixels are drawn as blocks. */
const SHARP_SCALE = 1.5

/**
 * Fits the guest's screen to the window, or shows it at its own size.
 *
 * Fitting never enlarges a little: at 1364 px for 1280, some strokes of a letter
 * are twice as thick as others, so the screen stays at its own size until it
 * can be drawn half as large again. From there blocks beat blur, since a text
 * console is a tiny framebuffer. Made smaller it is smoothed, or letters lose
 * whole strokes.
 *
 * At its own size a screen larger than the window is moved by dragging.
 */
const useDisplay = (
    rfb: RFB | null,
    target: RefObject<HTMLDivElement | null>,
    fits: boolean
) => {
    useEffect(() => {
        const element = target.current
        const canvas = element?.querySelector('canvas')
        if (!rfb || !element || !canvas) return

        const update = () => {
            rfb.clipViewport = !fits
            // Clipped, the canvas is as large as the window rather than the
            // guest, so it is only measured after clipping is off.
            const scale = Math.min(
                element.clientWidth / canvas.width,
                element.clientHeight / canvas.height
            )
            const isSharp = scale >= SHARP_SCALE
            rfb.scaleViewport = fits && (scale < 1 || isSharp)
            element.dataset.sharp = String(fits && isSharp)
        }
        const updateDrag = () => {
            rfb.dragViewport = rfb.clippingViewport
        }

        update()
        updateDrag()

        const resize = new ResizeObserver(update)
        resize.observe(element)
        // The guest changing its resolution.
        const mode = new MutationObserver(update)
        mode.observe(canvas, { attributeFilter: ['width', 'height'] })
        rfb.addEventListener('clippingviewport', updateDrag)

        return () => {
            resize.disconnect()
            mode.disconnect()
            rfb.removeEventListener('clippingviewport', updateDrag)
        }
    }, [rfb, target, fits])
}

export default useDisplay
