/*
 * The control that opened a confirmation or a dialog, for the morph that grows
 * out of it (`TriggerConfirm`, `DialogContent placement='trigger'`; the
 * Motion board's "Dialog from its trigger").
 *
 * Most confirmations come from `useConfirmationStore().confirm()`, which is
 * handed options rather than an element, and dialogs open from state, so
 * asking every call site for its trigger would miss most of them. The press
 * that asked is simply the last one before the confirmation or dialog opens,
 * so this remembers which control each press landed on and when.
 */

interface Press {
    element: HTMLElement
    at: number
}

let lastPress: Press | null = null

/*
 * Anything opened later than this after a press was opened by something else
 * (a timer, a query settling, a route change).
 */
const PRESS_WINDOW_MS = 1000

const PRESSABLE = 'button, [role="button"], a'

/*
 * A control inside one of these goes away or loses its place when the card
 * opens: a menu or listbox closes after its item is picked, and a popover or
 * dialog would sit under the card. What they open stays centered.
 */
const TRANSIENT = [
    '[role="menu"]',
    '[role="listbox"]',
    '[role="dialog"]',
    '[role="alertdialog"]',
    '[data-slot="popover-content"]',
    '[data-slot="dropdown-menu-content"]',
    '[data-slot="dropdown-menu-sub-content"]',
    '[data-slot="dialog-content"]',
    '[data-slot="alert-dialog-content"]',
    '[data-slot="sheet-content"]',
    '[data-slot="drawer-content"]',
].join(', ')

const remember = (target: EventTarget | null) => {
    const element = target instanceof Element ? target.closest(PRESSABLE) : null

    lastPress =
        element instanceof HTMLElement
            ? { element, at: performance.now() }
            : null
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

/** Laid out, painted and at least partly inside the viewport. */
const isOnScreen = (element: HTMLElement) => {
    if (!element.isConnected) return false

    if (
        typeof element.checkVisibility === 'function' &&
        !element.checkVisibility({
            opacityProperty: true,
            visibilityProperty: true,
        })
    ) {
        return false
    }

    const rect = element.getBoundingClientRect()

    return (
        rect.width > 0 &&
        rect.height > 0 &&
        rect.bottom > 0 &&
        rect.right > 0 &&
        rect.top < window.innerHeight &&
        rect.left < window.innerWidth
    )
}

/** The last control pressed, if it is still on the page. */
export const lastPressed = (): HTMLElement | null =>
    lastPress?.element.isConnected ? lastPress.element : null

/**
 * The control a confirmation or dialog should grow out of, or `null` to
 * center it.
 *
 * `auto` takes the last press if it was within the last second, its control
 * is still on screen, and that control is not inside a menu, listbox,
 * popover or open dialog. `force` skips the time and container checks but
 * still needs a control on screen to anchor to.
 */
export const pressedTrigger = (force = false): HTMLElement | null => {
    if (!lastPress) return null

    const { element, at } = lastPress

    if (!isOnScreen(element)) return null

    if (force) return element

    if (performance.now() - at > PRESS_WINDOW_MS) return null

    if (element.closest(TRANSIENT)) return null

    return element
}
