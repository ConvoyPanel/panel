import { useLayoutEffect } from 'react'

/*
 * A dialog grows out of whatever opened it (the Motion board's "Dialog from its
 * trigger"): it starts over the trigger at the trigger's width, then moves to
 * the centre while it scales up. Closing runs the same path back.
 *
 * Dialogs here open from buttons, from menu items and from store calls such as
 * `confirm()`, so asking every call site for its trigger element would miss
 * most of them. The press that opened a dialog is simply the last one before it
 * mounts, so this remembers where each press landed and a popup that mounts
 * right after one starts from there.
 *
 * The popup itself never moves its transform origin. It is offset with
 * `translate` and scaled about its own centre, which traces the same path as
 * scaling about the trigger but leaves the origin where the nested-dialog
 * stack maths in app.css (`.dialog-popup`) expects it.
 */

interface Press {
    rect: DOMRect
    at: number
}

let lastPress: Press | null = null

/*
 * A popup that mounts later than this after a press was opened by something
 * else (a timer, a query settling, a route change) and keeps the plain
 * entrance from the centre.
 */
const PRESS_WINDOW_MS = 1000

const TRIGGER_SELECTOR =
    'button, a, summary, label, [role="menuitem"], [role="menuitemradio"], [role="menuitemcheckbox"], [role="option"], [role="tab"], [role="button"]'

const remember = (target: EventTarget | null) => {
    if (!(target instanceof Element)) return

    const element = target.closest(TRIGGER_SELECTOR) ?? target

    lastPress = { rect: element.getBoundingClientRect(), at: performance.now() }
}

if (typeof document !== 'undefined') {
    document.addEventListener('pointerdown', event => remember(event.target), {
        capture: true,
        passive: true,
    })
    document.addEventListener(
        'keydown',
        event => {
            if (event.key === 'Enter' || event.key === ' ') {
                remember(event.target)
            }
        },
        { capture: true }
    )
}

const recentTrigger = () =>
    lastPress && performance.now() - lastPress.at < PRESS_WINDOW_MS
        ? lastPress.rect
        : null

/**
 * Set `--dialog-from-x`, `--dialog-from-y` and `--dialog-from-scale` on a popup
 * that just mounted: the offset from its resting centre to the trigger's
 * centre, and the trigger's width as a fraction of its own (clamped, so an icon
 * button does not start the dialog as a speck). The popup's starting and ending
 * styles read them; with none set they fall back to a plain fade and a small
 * scale from the centre.
 *
 * `kind` names what drives the entrance. The popup has already had its style
 * computed once by the time a layout effect runs, so the entrance is switched
 * off while the variables go in and back on afterwards: a CSS transition would
 * otherwise animate from the variable-less start to the real one, and a
 * keyframe animation would already be running from the wrong place.
 */
export const useGrowFromTrigger = (
    popup: HTMLElement | null,
    kind: 'transition' | 'animation' = 'transition'
) => {
    useLayoutEffect(() => {
        if (!popup) return

        const trigger = recentTrigger()

        if (!trigger) return

        popup.style.setProperty(kind, 'none')

        // Scaling about the centre leaves the centre where it is, so the box
        // in its starting style still says where the popup will settle.
        const box = popup.getBoundingClientRect()
        const width = popup.offsetWidth

        if (width > 0) {
            const dx =
                trigger.left + trigger.width / 2 - (box.left + box.width / 2)
            const dy =
                trigger.top + trigger.height / 2 - (box.top + box.height / 2)
            const scale = Math.min(Math.max(trigger.width / width, 0.25), 0.96)

            popup.style.setProperty('--dialog-from-x', `${Math.round(dx)}px`)
            popup.style.setProperty('--dialog-from-y', `${Math.round(dy)}px`)
            popup.style.setProperty('--dialog-from-scale', scale.toFixed(3))

            // Flush the new start while the entrance is still off.
            void popup.offsetWidth
        }

        popup.style.removeProperty(kind)
    }, [popup, kind])
}
