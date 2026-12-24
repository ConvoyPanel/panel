import { cn } from '@/utils'
import { Dialog as DialogPrimitive } from '@base-ui/react/dialog'
import { useMergedRefs } from '@base-ui/utils/useMergedRefs'
import { Trans } from '@lingui/react/macro'
import { IconX } from '@tabler/icons-react'
import {
    CSSProperties,
    ComponentProps,
    createContext,
    useCallback,
    useContext,
    useEffect,
    useId,
    useLayoutEffect,
    useMemo,
    useState,
} from 'react'

import { DialogOverlay, DialogPortal } from '@/components/ui/Dialog'
import {
    HoldWhileClosing,
    OverlayPresence,
} from '@/components/ui/Dialog/held-content.tsx'
import { pressedTrigger } from '@/components/ui/Dialog/pressed-trigger.ts'
import { useTriggerMorph } from '@/components/ui/Dialog/trigger-morph.ts'

type DialogPopupProps = ComponentProps<typeof DialogPrimitive.Popup>
type ReportDialogHeight = (id: string, height: number | null) => void

const DialogStackContext = createContext<ReportDialogHeight | null>(null)

type DialogStackStyle = CSSProperties & {
    '--dialog-height': string
    '--frontmost-dialog-height': string
}

/*
 * A centered dialog opens where it rests: it fades in and scales up from 96%.
 * Opening takes 340ms on the shell's easing and closing is faster, with the
 * fade shorter than the scale so the popup is solid well before it settles.
 * `top` is in the list for the nested-dialog stack (app.css, `.dialog-popup`).
 * Under reduced motion only the fade is left.
 *
 * `placement='trigger'` grows the dialog out of the button that opened it
 * instead (see `TriggerPopup` below). A quick yes or no from a button is
 * `TriggerConfirm`, on the same morph.
 */
const motion = [
    'data-starting-style:opacity-0 data-ending-style:opacity-0',
    'motion-safe:data-starting-style:[scale:0.96] motion-safe:data-ending-style:[scale:0.96]',
    '[transition:opacity_200ms_ease-out,scale_340ms_var(--ease-drawer),top_340ms_var(--ease-drawer)]',
    'data-ending-style:[transition:opacity_150ms_ease-in,scale_220ms_var(--ease-drawer),top_220ms_var(--ease-drawer)]',
    'motion-reduce:[transition:opacity_150ms_ease-out]',
]

const placements = {
    /*
     * Centered. `dialog-popup` (app.css) owns `top` and `scale` so a nested
     * dialog can push its parent back; nothing here may set either at rest.
     *
     * The popup is centered by `-translate-y-1/2`, so without a height bound a
     * tall form does not push the page down: it grows past both edges of the
     * viewport at once and its title and submit button end up off-screen
     * (measured on the firewall rule dialog: 1074px of popup in a 900px
     * window). A dialog that expects to be tall should still scroll its own
     * body, which keeps the header and footer pinned; this is the backstop.
     */
    center: [
        'dialog-popup left-1/2 max-h-[calc(100dvh-2rem)] -translate-x-1/2 -translate-y-1/2',
    ],
    // Anchored near the top, for the command bar: its list grows downwards
    // as results arrive instead of the whole popup re-centering.
    top: ['top-[12vh] left-1/2 max-h-[76dvh] -translate-x-1/2'],
}

/*
 * A nested dialog has no backdrop of its own, so tint the measured and offset
 * parent to make the stack legible.
 */
const nestedTint =
    'after:bg-foreground/5 after:pointer-events-none after:absolute after:inset-0 after:rounded-[inherit] after:opacity-0 after:transition-opacity after:duration-200 data-nested-dialog-open:after:opacity-100'

/** A footer with its own way out (Cancel, Close) drops the corner close. */
const footerHidesCornerClose =
    '[&:has([data-slot=dialog-footer]_[data-dialog-close])>[data-slot=dialog-corner-close]]:hidden'

/*
 * A dialog grown from its trigger is a short chooser rather than a form, so
 * it takes one width narrower than the centered 520px: the card stays close to
 * the button it came from.
 */
const TRIGGER_WIDTH = 400

/*
 * The page stays in view behind a dialog that grew from a button on it: the
 * faint scrim of `TriggerConfirm`, on the morph's timing.
 */
const triggerBackdrop =
    'bg-black/6 dark:bg-black/30 duration-[340ms] data-ending-style:duration-[220ms] data-ending-style:ease-out motion-reduce:duration-150'

const surfaces = {
    // Dialogs are solid (handoff section 6): white, radius 18, the ring and
    // the 24/60 shadow, 20px in from every edge, 16px between rows. 520px is
    // the NewServerQuick dialog; wider forms pass their own `sm:max-w-*`.
    solid: 'bg-popover rounded-dialog shadow-dialog gap-4 p-5 sm:max-w-[520px]',
    // The command bar (Frost board): glass, radius 16, a 6px inset.
    glass: 'glass gap-0.5 rounded-2xl p-1.5 sm:max-w-[560px]',
}

interface DialogContentProps extends DialogPopupProps {
    /**
     * `center` for dialogs; `top` keeps a growing list from re-centering.
     * `trigger` grows a short chooser out of the button pressed to open it,
     * and opens centered when there is none on screen (a menu entry, a
     * shortcut). Only the solid surface grows.
     */
    placement?: keyof typeof placements | 'trigger'
    /** `solid` for every dialog; `glass` only for the command bar. */
    surface?: keyof typeof surfaces
    /**
     * The corner close button. It hides itself whenever the footer holds a
     * `DialogClose` (Cancel, Close), so a dialog never offers two ways out in
     * one glance; pass `false` to drop it everywhere.
     */
    showCloseButton?: boolean
    backdropClassName?: string
}

const DialogContent = ({
    className,
    children,
    ref,
    style,
    placement = 'center',
    surface = 'solid',
    showCloseButton = true,
    backdropClassName,
    ...props
}: DialogContentProps) => {
    const parentReporter = useContext(DialogStackContext)
    const dialogId = useId()
    const [popup, setPopup] = useState<HTMLDivElement | null>(null)
    const [ownHeight, setOwnHeight] = useState(0)
    const [frontmostDescendantHeight, setFrontmostDescendantHeight] = useState<
        number | null
    >(null)
    const descendantHeights = useMemo(() => new Map<string, number>(), [])
    const mergedRef = useMergedRefs(ref, setPopup)

    useLayoutEffect(() => {
        if (!popup) return

        const measure = (entry?: ResizeObserverEntry) => {
            const height = entry?.borderBoxSize[0]?.blockSize

            setOwnHeight(height ?? popup.offsetHeight)
        }

        measure()

        const observer = new ResizeObserver(entries => measure(entries[0]))
        observer.observe(popup, { box: 'border-box' })

        return () => observer.disconnect()
    }, [popup])

    const reportDescendantHeight = useCallback(
        (id: string, height: number | null) => {
            if (height === null) descendantHeights.delete(id)
            else descendantHeights.set(id, height)

            const heights = Array.from(descendantHeights.values())

            setFrontmostDescendantHeight(heights[heights.length - 1] ?? null)
        },
        [descendantHeights]
    )

    const frontmostHeight = frontmostDescendantHeight ?? ownHeight

    useLayoutEffect(() => {
        if (!parentReporter || frontmostHeight === 0) return

        parentReporter(dialogId, frontmostHeight)

        return () => parentReporter(dialogId, null)
    }, [dialogId, frontmostHeight, parentReporter])

    const stackStyle = {
        '--dialog-height': `${ownHeight}px`,
        '--frontmost-dialog-height': `${frontmostHeight}px`,
        ...style,
    } as DialogStackStyle

    return (
        <DialogPortal>
            <DialogLayer
                ref={mergedRef}
                style={stackStyle}
                className={className}
                placement={placement}
                surface={surface}
                backdropClassName={backdropClassName}
                {...props}
            >
                <OverlayPresence />
                <DialogStackContext.Provider value={reportDescendantHeight}>
                    <HoldWhileClosing>{children}</HoldWhileClosing>
                </DialogStackContext.Provider>
                {showCloseButton && (
                    <DialogPrimitive.Close
                        data-slot={'dialog-corner-close'}
                        className={
                            // Centered on the title's 24px line.
                            'text-faint hover:bg-hover hover:text-foreground focus-visible:shadow-focus rounded-control absolute top-4.5 right-4.5 flex size-7 items-center justify-center transition-colors outline-none disabled:pointer-events-none'
                        }
                    >
                        <IconX className={'size-4'} />
                        <span className={'sr-only'}>
                            <Trans>Close</Trans>
                        </span>
                    </DialogPrimitive.Close>
                )}
            </DialogLayer>
        </DialogPortal>
    )
}
DialogContent.displayName = 'DialogContent'

/**
 * The backdrop and popup. It sits inside the portal, which mounts it on every
 * open, so the button a `trigger` dialog grows from is the one pressed for
 * this open.
 */
const DialogLayer = ({
    className,
    placement,
    surface,
    backdropClassName,
    finalFocus,
    ...props
}: Omit<DialogContentProps, 'showCloseButton'> & {
    placement: NonNullable<DialogContentProps['placement']>
    surface: NonNullable<DialogContentProps['surface']>
}) => {
    const [trigger] = useState(() =>
        placement === 'trigger' && surface === 'solid' ? pressedTrigger() : null
    )

    if (trigger) {
        return (
            <>
                <DialogOverlay
                    className={cn(triggerBackdrop, backdropClassName)}
                />
                <DialogPrimitive.Popup
                    data-slot={'dialog-content'}
                    className={className}
                    // The button was hidden while the dialog stood in for
                    // it, and blurred when it grew; focus goes back to it.
                    finalFocus={finalFocus ?? (() => trigger)}
                    render={(popupProps, { open }) => (
                        <TriggerPopup
                            {...popupProps}
                            trigger={trigger}
                            open={open}
                        />
                    )}
                    {...props}
                />
            </>
        )
    }

    return (
        <>
            <DialogOverlay className={backdropClassName} />
            <DialogPrimitive.Popup
                data-slot={'dialog-content'}
                finalFocus={finalFocus}
                className={cn(
                    // `grid-cols-[minmax(0,1fr)]` rather than the implicit
                    // `auto` column: a grid item's automatic minimum size is
                    // its min-content, so one unbreakable string (an SSH key,
                    // a token) sized the column past the max width and the
                    // header, fields and footer rendered wider than the popup.
                    'text-popover-foreground fixed z-50 grid w-full max-w-[calc(100%-2rem)] grid-cols-[minmax(0,1fr)] overflow-y-auto text-sm outline-none',
                    surfaces[surface],
                    placements[placement === 'trigger' ? 'center' : placement],
                    motion,
                    nestedTint,
                    footerHidesCornerClose,
                    className
                )}
                {...props}
            />
        </>
    )
}

/**
 * The dialog grown from its trigger, on the morph `TriggerConfirm` uses
 * (`trigger-morph.ts`). The popup Base UI renders is the morphing box, so the
 * focus trap, Escape, the backdrop and nested dialogs work as in any dialog,
 * and Base UI unmounts it once the box has shrunk back into the button.
 *
 * Inside the box, the dialog's own content keeps the solid surface's padding
 * and rows and the caller's class names, laid out at its final 400px the
 * whole time. It follows the button if the window is resized.
 */
const TriggerPopup = ({
    trigger,
    open,
    ref,
    className,
    style,
    children,
    ...props
}: ComponentProps<'div'> & { trigger: HTMLElement; open: boolean }) => {
    const morph = useTriggerMorph({ trigger, open, minWidth: TRIGGER_WIDTH })
    const boxRef = useMergedRefs(ref, morph.boxRef)
    const { phase, reposition, styles } = morph

    useEffect(() => {
        if (phase !== 'open') return

        window.addEventListener('resize', reposition)

        return () => window.removeEventListener('resize', reposition)
    }, [phase, reposition])

    return (
        <div
            ref={boxRef}
            {...props}
            className={cn(
                'text-popover-foreground fixed top-0 left-0 z-50 overflow-hidden text-sm outline-none',
                nestedTint
            )}
            style={{
                ...style,
                ...styles.box,
                // Back in the button, waiting for Base UI to unmount it.
                ...(phase === 'done' ? { visibility: 'hidden' } : null),
            }}
        >
            <div
                ref={morph.labelRef}
                aria-hidden={'true'}
                className={'absolute left-1/2'}
                style={styles.label}
            />
            <div
                ref={morph.contentRef}
                className={cn(
                    'absolute left-1/2 grid max-h-[calc(100dvh-1rem)] grid-cols-[minmax(0,1fr)] gap-4 overflow-y-auto p-5',
                    footerHidesCornerClose,
                    className
                )}
                style={styles.content}
            >
                {children}
            </div>
        </div>
    )
}

export default DialogContent
