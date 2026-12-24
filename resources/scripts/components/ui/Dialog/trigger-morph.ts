import {
    CSSProperties,
    useCallback,
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

/*
 * The morph behind the Motion board's "Dialog from its trigger", shared by
 * `TriggerConfirm` and `DialogContent placement='trigger'`.
 *
 * The box starts as an exact copy of the button's box: its rect, radius,
 * background and shadow. It grows to a solid dialog card centered on the button
 * with its top 14px above the button's, while the button's label fades out
 * and the content fades in. Closing runs the same path back into the button,
 * which is hidden until then so the box reads as the button itself.
 *
 * The content is laid out at the card's final width the whole time, so it
 * never reflows while the box grows around it. The card stays 8px inside the
 * viewport, and grows upwards when there is no room below, with its bottom
 * edge 14px below the button's. Under reduced motion it fades in and out where
 * it rests, over the button.
 */

/** How far the card's top edge rises above the button's. */
const RISE = 14
/** The closest the card comes to the viewport's edges. */
const MARGIN = 8

/*
 * The color changes over the label's fade, not the whole move: from a dark
 * button (Open console) a 340ms blend leaves the growing card a flat mid gray
 * for most of the way. Closing turns it back as the label returns, which starts
 * while the content is still leaving: the card is never empty.
 */
const OPEN = {
    box: 'width 340ms var(--ease-drawer), height 340ms var(--ease-drawer), transform 340ms var(--ease-drawer), border-radius 340ms var(--ease-drawer), box-shadow 340ms ease-out, background-color 100ms ease-out',
    label: 'opacity 90ms ease-out, filter 90ms ease-out',
    content: 'opacity 220ms ease-out 70ms, filter 220ms ease-out 70ms',
    scrim: 'opacity 340ms ease-out',
}

const CLOSE = {
    box: 'width 220ms var(--ease-drawer), height 220ms var(--ease-drawer), transform 220ms var(--ease-drawer), border-radius 220ms var(--ease-drawer), box-shadow 220ms ease-out, background-color 100ms ease-out 50ms',
    label: 'opacity 130ms ease-out 50ms, filter 130ms ease-out 50ms',
    content: 'opacity 100ms ease-in, filter 100ms ease-in',
    scrim: 'opacity 220ms ease-out',
}

const OPEN_MS = 340
const CLOSE_MS = 220

const FADE = 'opacity 150ms ease-out'
const FADE_MS = 150

const BLUR = 'blur(3px)'

/*
 * The text styles the label copy takes from the button. A button can be
 * sized by its container (a tray's 28px buttons), and the copy sits outside
 * it, in the card.
 */
const LABEL_STYLES = [
    'color',
    'font-size',
    'font-weight',
    'line-height',
    'letter-spacing',
    'padding-left',
    'padding-right',
    'gap',
] as const

export type MorphPhase = 'measure' | 'from' | 'open' | 'closing' | 'done'

interface Look {
    x: number
    y: number
    width: number
    height: number
    radius: string
    background: string
    shadow: string
}

interface Frames {
    /** The button's box, where the card starts and ends. */
    start: Look
    /** The card at rest. */
    end: Look
    /** Not enough room below the button, so the card grows upwards. */
    upward: boolean
    /** Fade in place instead of growing: reduced motion, or a lost button. */
    fade: boolean
}

/** A box-shadow list, split on the commas between shadows only. */
const splitShadows = (value: string) =>
    !value || value.trim() === 'none'
        ? []
        : value
              .split(/,(?![^(]*\))/)
              .map(shadow => shadow.trim())
              .filter(Boolean)

/** The same shadow with no color, so it can fade in or out of a list. */
const clearShadow = (shadow: string) =>
    shadow.replace(
        /[a-z-]+\([^)]*\)|#[\da-f]{3,8}\b|\btransparent\b|\bcurrentcolor\b/i,
        'rgba(0, 0, 0, 0)'
    )

/*
 * Both shadow lists hold the button's shadows and then the dialog's, with the
 * ones that should not show made transparent. Lists of the same length and
 * the same inset flags interpolate shadow by shadow; otherwise the browser
 * would swap the whole list halfway through.
 */
const shadowsBetween = (button: string[], dialog: string[]) => ({
    start: [...button, ...dialog.map(clearShadow)].join(', ') || 'none',
    end: [...button.map(clearShadow), ...dialog].join(', ') || 'none',
})

/** A computed color without its alpha, and the alpha. */
const splitAlpha = (color: string) => {
    const slash = color.match(/^(.*\S)\s*\/\s*([\d.]+)(%?)\s*\)$/)

    if (slash) {
        return {
            opaque: `${slash[1]})`,
            alpha: Number(slash[2]) / (slash[3] ? 100 : 1),
        }
    }

    const rgba = color.match(/^rgba\(([^,]+),([^,]+),([^,]+),\s*([\d.]+)\)$/)

    if (rgba) {
        return {
            opaque: `rgb(${rgba[1]},${rgba[2]},${rgba[3]})`,
            alpha: Number(rgba[4]),
        }
    }

    return { opaque: color, alpha: color === 'transparent' ? 0 : 1 }
}

/**
 * The button's background as it shows on the page: its own color over
 * whatever its ancestors paint, down to the first opaque one. A hovered
 * button is translucent (`bg-primary/88`, `bg-hover`), and a translucent
 * start would let the page show through the card while it grows.
 */
const paintedBackground = (trigger: HTMLElement) => {
    const layers: ReturnType<typeof splitAlpha>[] = []
    let base = 'var(--background)'

    for (
        let node: HTMLElement | null = trigger;
        node;
        node = node.parentElement
    ) {
        const layer = splitAlpha(getComputedStyle(node).backgroundColor)

        if (layer.alpha >= 1) {
            base = layer.opaque
            break
        }

        if (layer.alpha > 0) layers.push(layer)
    }

    return layers.reduceRight(
        (under, { opaque, alpha }) =>
            `color-mix(in srgb, ${opaque} ${Math.round(alpha * 1000) / 10}%, ${under})`,
        base
    )
}

/**
 * The button's box and look, as the card's first and last frame. Its own
 * transitions are held off for the read, so a press still scaling back or a
 * focus ring still fading is read at rest rather than mid-way.
 */
const readButton = (trigger: HTMLElement) => {
    const transition = trigger.style.transition

    trigger.style.transition = 'none'

    const rect = trigger.getBoundingClientRect()
    const style = getComputedStyle(trigger)
    // The offset size ignores any scale, and a scale about the center leaves
    // the center in place.
    const width = trigger.offsetWidth || rect.width
    const height = trigger.offsetHeight || rect.height
    const look = {
        x: rect.left + rect.width / 2 - width / 2,
        y: rect.top + rect.height / 2 - height / 2,
        width,
        height,
        radius: style.borderRadius,
        background: paintedBackground(trigger),
        shadows: splitShadows(style.boxShadow),
    }

    trigger.style.transition = transition

    return look
}

/**
 * Centered on the button and clamped to the viewport, rising 14px above it.
 * Without room below, the bottom edge sits 14px below the button's instead.
 */
const placeCard = (
    button: ReturnType<typeof readButton>,
    width: number,
    height: number
) => {
    const viewportWidth = document.documentElement.clientWidth
    const viewportHeight = window.innerHeight
    const centered = button.x + button.width / 2 - width / 2
    const x = Math.max(
        MARGIN,
        Math.min(centered, viewportWidth - MARGIN - width)
    )
    const below = button.y - RISE
    const upward = below + height > viewportHeight - MARGIN
    const y = upward ? button.y + button.height + RISE - height : below

    return {
        x: Math.round(x),
        y: Math.round(Math.max(MARGIN, y)),
        upward,
    }
}

/**
 * The card at a new content height, keeping the edge it grows from: its top
 * when it grows downwards, unless that would run off the bottom, and its
 * bottom when it grows upwards.
 */
const refit = (end: Look, height: number, upward: boolean): Look => {
    const y = upward
        ? end.y + end.height - height
        : Math.min(end.y, window.innerHeight - MARGIN - height)

    return { ...end, height, y: Math.round(Math.max(MARGIN, y)) }
}

/**
 * A static copy of the button for the label that fades: inert, hidden from
 * assistive tech, without ids, and without the button's own surface, which
 * the card draws instead.
 */
const copyLabel = (trigger: HTMLElement) => {
    const copy = trigger.cloneNode(true) as HTMLElement
    const computed = getComputedStyle(trigger)

    for (const element of [copy, ...copy.querySelectorAll('[id]')]) {
        element.removeAttribute('id')
    }

    copy.inert = true
    copy.setAttribute('aria-hidden', 'true')
    copy.setAttribute('tabindex', '-1')

    for (const property of LABEL_STYLES) {
        copy.style.setProperty(property, computed.getPropertyValue(property))
    }

    Object.assign(copy.style, {
        position: 'absolute',
        inset: '0',
        width: '100%',
        height: '100%',
        margin: '0',
        visibility: 'visible',
        background: 'transparent',
        boxShadow: 'none',
        transform: 'none',
        scale: 'none',
        transition: 'none',
        pointerEvents: 'none',
    })

    return copy
}

const prefersReducedMotion = () =>
    typeof window !== 'undefined' &&
    window.matchMedia('(prefers-reduced-motion: reduce)').matches

interface TriggerMorphOptions {
    /** The button the card grows out of. Hidden while the card stands in. */
    trigger: HTMLElement
    open: boolean
    /** The card's width, or the button's if that is wider. */
    minWidth: number
    /**
     * After the close, once the button is back. `fromCard` says focus was in
     * the card (or nowhere) just before, so a caller can return it to the
     * button without taking it from somewhere the person moved it.
     */
    onFinish?: (fromCard: boolean) => void
}

/**
 * Runs the morph. Put `boxRef` on the fixed box, `labelRef` on an empty,
 * absolutely positioned layer inside it for the label copy, and `contentRef`
 * on the content, also absolutely positioned inside it; then spread the
 * matching `styles`. `phase` is `done` once the close has finished.
 */
export const useTriggerMorph = ({
    trigger,
    open,
    minWidth,
    onFinish,
}: TriggerMorphOptions) => {
    const boxRef = useRef<HTMLDivElement | null>(null)
    const contentRef = useRef<HTMLDivElement | null>(null)
    const labelRef = useRef<HTMLDivElement | null>(null)
    const hiddenRef = useRef<string | null>(null)
    const onFinishRef = useRef(onFinish)

    const [reduced] = useState(prefersReducedMotion)
    const [phase, setPhase] = useState<MorphPhase>('measure')
    const [frames, setFrames] = useState<Frames | null>(null)
    const [armed, setArmed] = useState(false)
    // The content is laid out at the card's final width from the start, so
    // it never reflows while the box grows around it.
    const [width] = useState(() =>
        Math.min(
            Math.max(minWidth, trigger.offsetWidth),
            document.documentElement.clientWidth - 2 * MARGIN
        )
    )

    useLayoutEffect(() => {
        onFinishRef.current = onFinish
    }, [onFinish])

    const showTrigger = useCallback(() => {
        if (hiddenRef.current === null) return

        trigger.style.visibility = hiddenRef.current
        hiddenRef.current = null
    }, [trigger])

    // Put the button back if the card goes away mid-animation, or is unmounted
    // by its owner (a dialog unmounts once its close has run). A layout
    // cleanup, so the button is back before anything tries to focus it.
    useLayoutEffect(() => showTrigger, [showTrigger])

    /** The card's looks for the button as it is now. */
    const framesFor = useCallback(
        (height: number, fade: boolean): Frames => {
            const box = boxRef.current
            const button = readButton(trigger)
            const { x, y, upward } = placeCard(button, width, height)
            const dialog = splitShadows(
                box
                    ? getComputedStyle(box).getPropertyValue(
                          '--elevation-dialog'
                      )
                    : ''
            )
            const shadows = shadowsBetween(button.shadows, dialog)
            const end: Look = {
                x,
                y,
                width,
                height,
                radius: 'var(--radius-dialog)',
                background: 'var(--popover)',
                shadow: fade ? dialog.join(', ') : shadows.end,
            }

            return {
                start: fade
                    ? end
                    : {
                          x: button.x,
                          y: button.y,
                          width: button.width,
                          height: button.height,
                          radius: button.radius,
                          background: button.background,
                          shadow: shadows.start,
                      },
                end,
                upward,
                fade,
            }
        },
        [trigger, width]
    )

    // Measure the content at its final width, take the button's look, and
    // stand in for the button before the first frame is painted.
    useLayoutEffect(() => {
        if (phase !== 'measure') return

        const content = contentRef.current

        if (!content) return

        // The card takes focus next; start from the button without its ring.
        trigger.blur()

        const next = framesFor(content.offsetHeight, reduced)

        if (!next.fade) {
            labelRef.current?.replaceChildren(copyLabel(trigger))
            hiddenRef.current = trigger.style.visibility
            trigger.style.visibility = 'hidden'
        }

        setFrames(next)
        setPhase('from')
    }, [phase, framesFor, reduced, trigger])

    // The first frame is now styled; flush it so the open state transitions
    // from it rather than replacing it.
    useLayoutEffect(() => {
        if (phase !== 'from') return

        void boxRef.current?.offsetWidth
        setPhase('open')
    }, [phase])

    const finish = useCallback(() => {
        const focused = document.activeElement
        const fromCard =
            !focused ||
            focused === document.body ||
            !!boxRef.current?.contains(focused)

        showTrigger()
        setPhase('done')
        onFinishRef.current?.(fromCard)
    }, [showTrigger])

    // Closing: shrink back into the button where it is now, with its current
    // label. A button that has gone (its row re-rendered away) gets a fade.
    useLayoutEffect(() => {
        if (open || phase === 'closing' || phase === 'done') return

        if (!frames || phase === 'measure') {
            finish()

            return
        }

        // The card keeps its side of the button; only the box it returns to
        // is read again.
        const next =
            frames.fade || !trigger.isConnected
                ? { ...frames, start: frames.end, fade: true }
                : {
                      ...frames,
                      start: framesFor(frames.end.height, false).start,
                  }

        if (!next.fade) labelRef.current?.replaceChildren(copyLabel(trigger))

        setFrames(next)
        setPhase('closing')
    }, [open, phase, frames, framesFor, finish, trigger])

    // The page hears the answer a moment after the card does, and only then
    // is a button that said "Restarting" back to "Restart", and narrower.
    useEffect(() => {
        if (phase !== 'closing' || frames?.fade) return

        const observer = new MutationObserver(() => {
            if (!trigger.isConnected) return

            labelRef.current?.replaceChildren(copyLabel(trigger))
            setFrames(
                current =>
                    current && {
                        ...current,
                        start: framesFor(current.end.height, false).start,
                    }
            )
        })

        observer.observe(trigger, {
            subtree: true,
            childList: true,
            characterData: true,
            attributeFilter: ['class'],
        })

        return () => observer.disconnect()
    }, [phase, frames?.fade, framesFor, trigger])

    useEffect(() => {
        if (phase !== 'closing') return

        const timer = window.setTimeout(
            finish,
            frames?.fade ? FADE_MS + 20 : CLOSE_MS + 20
        )

        return () => window.clearTimeout(timer)
    }, [phase, frames?.fade, finish])

    // The content takes clicks once the card has finished growing. When the
    // card grows upwards its content lands where the trigger was, and the
    // second click of a double click must not act on it.
    useEffect(() => {
        if (phase !== 'open') {
            setArmed(false)

            return
        }

        const timer = window.setTimeout(
            () => setArmed(true),
            frames?.fade ? FADE_MS : OPEN_MS
        )

        return () => window.clearTimeout(timer)
    }, [phase, frames?.fade])

    // Content that changes height after it opens (a notice that loads) takes
    // the box with it.
    const measured = phase !== 'measure'

    useEffect(() => {
        const content = contentRef.current

        if (!measured || !content) return

        const observer = new ResizeObserver(() => {
            const height = content.offsetHeight

            setFrames(current =>
                current && Math.abs(current.end.height - height) >= 0.5
                    ? {
                          ...current,
                          end: refit(current.end, height, current.upward),
                      }
                    : current
            )
        })

        observer.observe(content)

        return () => observer.disconnect()
    }, [measured])

    /** Places the card again for the button where it is now. */
    const reposition = useCallback(() => {
        const content = contentRef.current

        if (!content || !trigger.isConnected) return

        setFrames(current => {
            if (!current) return current

            const next = framesFor(content.offsetHeight, current.fade)

            return { ...current, end: next.end, upward: next.upward }
        })
    }, [framesFor, trigger])

    const isOpen = phase === 'open'
    // `done` keeps the close transitions. `finish` runs on a timer, and a
    // transition that started a frame late is still running then; dropping
    // the list would cancel it, and Base UI, waiting on the box's
    // animations, never unmounts the dialog after a cancel, which leaves its
    // invisible backdrop over the page.
    const moving = isOpen || phase === 'closing' || phase === 'done'
    const look = frames ? (isOpen ? frames.end : frames.start) : null
    const fade = frames?.fade ?? reduced
    const transitions = isOpen ? OPEN : CLOSE
    const edge = frames?.upward ? { bottom: 0 } : { top: 0 }

    const box: CSSProperties = look
        ? {
              width: look.width,
              height: look.height,
              transform: `translate(${look.x}px, ${look.y}px)`,
              borderRadius: look.radius,
              backgroundColor: look.background,
              boxShadow: look.shadow,
              opacity: fade && !isOpen ? 0 : 1,
              transition: moving ? (fade ? FADE : transitions.box) : 'none',
          }
        : { width, visibility: 'hidden' }

    const content: CSSProperties = {
        ...edge,
        width,
        marginLeft: -width / 2,
        opacity: isOpen || fade ? 1 : 0,
        filter: isOpen || fade ? 'none' : BLUR,
        transition: moving && !fade ? transitions.content : 'none',
        pointerEvents: isOpen && armed ? 'auto' : 'none',
    }

    const label: CSSProperties = {
        ...edge,
        width: frames?.start.width,
        height: frames?.start.height,
        marginLeft: -(frames?.start.width ?? 0) / 2,
        opacity: isOpen ? 0 : 1,
        filter: isOpen ? BLUR : 'none',
        transition: moving ? transitions.label : 'none',
        display: fade ? 'none' : undefined,
    }

    const scrim: CSSProperties = {
        opacity: isOpen ? 1 : 0,
        transition: moving ? (fade ? FADE : transitions.scrim) : 'none',
        pointerEvents: phase === 'closing' ? 'none' : 'auto',
    }

    return {
        boxRef,
        contentRef,
        labelRef,
        phase,
        armed,
        reposition,
        styles: { box, content, label, scrim },
    }
}
