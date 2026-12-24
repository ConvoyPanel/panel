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
import { usePinnedTop } from '@/components/ui/Dialog/pinned-top.ts'
import { pressedTrigger } from '@/components/ui/Dialog/pressed-trigger.ts'
import { useTriggerMorph } from '@/components/ui/Dialog/trigger-morph.ts'
import {
    OverSheetContext,
    useOverSheet,
} from '@/components/ui/Sheet/over-sheet.ts'

type DialogPopupProps = ComponentProps<typeof DialogPrimitive.Popup>

/** Where a dialog's edges are, in CSS. */
interface Edges {
    top: string
    bottom: string
}

/** What a dialog tells the ones stacked on it, and hears from them. */
interface DialogStack {
    /** Its bottom edge once it has stepped back for one of them. */
    bottom: string
    report: (id: string, edges: Edges | null) => void
}

const DialogStackContext = createContext<DialogStack | null>(null)

type DialogStackStyle = CSSProperties & {
    '--frontmost-dialog-bottom': string
    '--nested-dialog-top': string
}

/*
 * A centered dialog opens where it rests: it fades in and scales up from 96%.
 * From then on it keeps its top edge (`pinned-top.ts`).
 * Opening takes 340ms on the shell's easing and closing is faster, with the
 * fade shorter than the scale so the popup is solid well before it settles.
 * `top` is in the list for the nested-dialog stack (app.css, `.dialog-popup`).
 * Under reduced motion only the fade is left.
 *
 * A nested dialog lands on its parent's own fields and buttons, so it is
 * see-through for a few frames only, and not before `.dialog-popup` has
 * cleared that part of the parent.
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
    'data-nested:[transition:opacity_80ms_ease-out_60ms,scale_340ms_var(--ease-drawer),top_340ms_var(--ease-drawer)]',
    'data-nested:data-ending-style:[transition:opacity_80ms_linear,scale_220ms_var(--ease-drawer),top_220ms_var(--ease-drawer)]',
    'motion-reduce:data-nested:[transition:opacity_80ms_ease-out_60ms]',
    'motion-reduce:data-nested:data-ending-style:[transition:opacity_80ms_linear]',
]

const placements = {
    /*
     * Centered when it opens. `dialog-popup` (app.css) owns `top` and `scale`
     * so a nested dialog can push its parent back; nothing here may set either
     * at rest.
     *
     * Without a height bound a tall form runs off the bottom of the viewport
     * with its submit button. A dialog that expects to be tall should still
     * scroll its own body, which keeps the header and footer in place; this is
     * the backstop.
     */
    center: [
        'dialog-pinned dialog-popup left-1/2 max-h-[calc(100dvh-2rem)] -translate-x-1/2',
    ],
    // Anchored near the top, for the command bar: its list grows downwards
    // as results arrive instead of the whole popup re-centering.
    top: ['top-[12vh] left-1/2 max-h-[76dvh] -translate-x-1/2'],
}

/*
 * A nested dialog has no backdrop of its own, so tint the measured and offset
 * parent to make the stack legible. Darker in both themes: a lighter card
 * would look like the one in front.
 */
const nestedTint =
    'after:bg-(--stack-tint) after:pointer-events-none after:absolute after:inset-0 after:rounded-[inherit] after:opacity-0 after:transition-opacity after:duration-200 data-nested-dialog-open:after:opacity-100'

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
    const parent = useContext(DialogStackContext)
    const reportToParent = parent?.report
    const dialogId = useId()
    const [popup, setPopup] = useState<HTMLDivElement | null>(null)
    const pinned = usePinnedTop(popup, parent?.bottom)
    const [nested, setNested] = useState<Edges | null>(null)
    const [nestedDialogs] = useState(() => new Map<string, Edges>())
    const mergedRef = useMergedRefs(ref, setPopup)

    const report = useCallback(
        (id: string, edges: Edges | null) => {
            if (edges === null) nestedDialogs.delete(id)
            else nestedDialogs.set(id, edges)

            setNested(Array.from(nestedDialogs.values()).pop() ?? null)
        },
        [nestedDialogs]
    )

    const isMeasured = pinned.height > 0
    const { top } = pinned
    const bottom = nested?.bottom ?? pinned.bottom

    useLayoutEffect(() => {
        if (!reportToParent || !isMeasured) return

        reportToParent(dialogId, { top, bottom })

        return () => reportToParent(dialogId, null)
    }, [dialogId, isMeasured, top, bottom, reportToParent])

    // A dialog taller than the window scrolls, and what `.dialog-popup` paints
    // over it has to scroll along. It holds still under a nested one.
    useLayoutEffect(() => {
        popup?.style.setProperty('--dialog-scrolled', `${popup.scrollTop}px`)
    }, [popup, nested])

    const isPlaced = placement === 'center'
    const stack = useMemo(
        () => ({
            // Scaled to 95% about its middle.
            bottom: isPlaced ? `${top} + ${pinned.height * 0.975}px` : '0px',
            report,
        }),
        [isPlaced, top, pinned.height, report]
    )

    const stackStyle = {
        ...pinned.style,
        '--frontmost-dialog-bottom': nested?.bottom ?? '0px',
        '--nested-dialog-top': nested?.top ?? '0px',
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
                <OverSheetContext.Provider value={false}>
                    <DialogStackContext.Provider value={stack}>
                        <HoldWhileClosing>{children}</HoldWhileClosing>
                    </DialogStackContext.Provider>
                </OverSheetContext.Provider>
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
    const overSheet = useOverSheet()

    if (trigger) {
        return (
            <>
                <DialogOverlay
                    forceRender={overSheet}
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
            <DialogOverlay
                forceRender={overSheet}
                className={backdropClassName}
            />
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
