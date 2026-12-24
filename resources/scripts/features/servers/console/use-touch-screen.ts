import type { Terminal } from '@xterm/xterm'
import { type RefObject, useEffect, useEffectEvent } from 'react'

const TAP_MS = 500
/** How far a finger moves in a tap. */
const TAP_PX = 10
/** What is left of the speed after each millisecond. */
const FRICTION = 0.996
/** Pixels per millisecond at which the scrolling ends. */
const MIN_SPEED = 0.03

/**
 * Fingers on the console: a tap opens the phone's keyboard, and in the terminal
 * a drag scrolls. noVNC turns drags on a display into the guest's own mouse.
 */
const useTouchScreen = (
    target: RefObject<HTMLDivElement | null>,
    terminal: Terminal | null,
    isUsed: boolean,
    onTap: () => void
) => {
    const tapped = useEffectEvent(onTap)

    useEffect(() => {
        const element = target.current
        if (!isUsed || !element) return

        let start: { x: number; y: number; at: number } | null = null
        let last = { y: 0, at: 0 }
        let speed = 0
        let isDragging = false
        /** Pixels that don't make a whole line yet. */
        let rest = 0
        let frame = 0

        const scroll = (pixels: number, touch: { x: number; y: number }) => {
            const screen = element.querySelector('.xterm-screen')
            if (!terminal || !screen) return

            // With a keyboard on a low screen, not even its own lines fit.
            const top = element.scrollTop
            element.scrollTop += pixels
            rest += pixels - (element.scrollTop - top)

            const lineHeight = screen.clientHeight / terminal.rows
            const lines = Math.trunc(rest / lineHeight)
            if (lines === 0) return
            rest -= lines * lineHeight

            if (
                terminal.buffer.active.type === 'normal' &&
                terminal.modes.mouseTrackingMode === 'none'
            ) {
                return terminal.scrollLines(lines)
            }

            // A program that fills the screen scrolls itself, by its wheel or
            // its arrow keys. xterm knows which.
            for (let line = 0; line < Math.abs(lines); line += 1) {
                screen.dispatchEvent(
                    new WheelEvent('wheel', {
                        deltaMode: WheelEvent.DOM_DELTA_LINE,
                        deltaY: Math.sign(lines),
                        clientX: touch.x,
                        clientY: touch.y,
                        bubbles: true,
                        cancelable: true,
                    })
                )
            }
        }

        const glide = (touch: { x: number; y: number }) => {
            let before = performance.now()
            const step = (now: number) => {
                const passed = now - before
                before = now
                speed *= FRICTION ** passed
                if (Math.abs(speed) < MIN_SPEED) return

                scroll(speed * passed, touch)
                frame = requestAnimationFrame(step)
            }
            frame = requestAnimationFrame(step)
        }

        const onStart = (event: TouchEvent) => {
            cancelAnimationFrame(frame)
            const [touch] = event.touches
            start =
                event.touches.length === 1
                    ? { x: touch.clientX, y: touch.clientY, at: Date.now() }
                    : null
            last = { y: touch.clientY, at: performance.now() }
            speed = 0
            rest = 0
            isDragging = false
        }

        const onMove = (event: TouchEvent) => {
            const [touch] = event.touches
            if (!start || event.touches.length > 1) {
                start = null

                return
            }

            const moved = Math.hypot(
                touch.clientX - start.x,
                touch.clientY - start.y
            )
            if (!isDragging && moved < TAP_PX) return
            isDragging = true
            if (!terminal) return

            const now = performance.now()
            const pixels = last.y - touch.clientY
            speed = pixels / Math.max(1, now - last.at)
            last = { y: touch.clientY, at: now }
            scroll(pixels, { x: touch.clientX, y: touch.clientY })
        }

        const onEnd = () => {
            if (!start) return

            if (!isDragging && Date.now() - start.at < TAP_MS) tapped()
            // A finger that rested before it left throws nothing.
            else if (terminal && performance.now() - last.at < 50) glide(start)
            start = null
        }

        const onCancel = () => {
            start = null
        }

        // A program that opens while it still glides would get arrow keys.
        const opened = terminal?.buffer.onBufferChange(() => {
            cancelAnimationFrame(frame)
        })

        // In the capture phase, as noVNC keeps the events of its canvas.
        const options = { capture: true, passive: true }
        element.addEventListener('touchstart', onStart, options)
        element.addEventListener('touchmove', onMove, options)
        element.addEventListener('touchend', onEnd, options)
        element.addEventListener('touchcancel', onCancel, options)

        return () => {
            cancelAnimationFrame(frame)
            opened?.dispose()
            element.removeEventListener('touchstart', onStart, options)
            element.removeEventListener('touchmove', onMove, options)
            element.removeEventListener('touchend', onEnd, options)
            element.removeEventListener('touchcancel', onCancel, options)
        }
    }, [target, terminal, isUsed])
}

export default useTouchScreen
