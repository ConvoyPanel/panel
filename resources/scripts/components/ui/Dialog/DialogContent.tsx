import { cn } from '@/utils'
import { Dialog as DialogPrimitive } from '@base-ui/react/dialog'
import { useMergedRefs } from '@base-ui/utils/useMergedRefs'
import { IconX } from '@tabler/icons-react'
import {
    CSSProperties,
    ComponentProps,
    createContext,
    useCallback,
    useContext,
    useId,
    useLayoutEffect,
    useMemo,
    useState,
} from 'react'

import { DialogOverlay, DialogPortal } from '@/components/ui/Dialog'
import { useGrowFromTrigger } from '@/components/ui/Dialog/dialog-motion.ts'

type DialogPopupProps = ComponentProps<typeof DialogPrimitive.Popup>
type ReportDialogHeight = (id: string, height: number | null) => void

const DialogStackContext = createContext<ReportDialogHeight | null>(null)

type DialogStackStyle = CSSProperties & {
    '--dialog-height': string
    '--frontmost-dialog-height': string
}

/*
 * Grow out of the trigger (dialog-motion.ts): the starting and ending styles
 * sit on the trigger at its width, and the open state is the popup's own
 * placement. Opening takes 340ms on the shell's easing and closing is faster,
 * with the fade shorter than the move so the popup is solid well before it
 * lands. Under reduced motion only the fade is left.
 */
const motion = [
    'data-starting-style:opacity-0 data-ending-style:opacity-0',
    'motion-safe:data-starting-style:[scale:var(--dialog-from-scale,0.96)] motion-safe:data-ending-style:[scale:var(--dialog-from-scale,0.96)]',
    '[transition:opacity_200ms_ease-out,translate_340ms_var(--ease-drawer),scale_340ms_var(--ease-drawer),top_340ms_var(--ease-drawer)]',
    'data-ending-style:[transition:opacity_150ms_ease-in,translate_220ms_var(--ease-drawer),scale_220ms_var(--ease-drawer),top_220ms_var(--ease-drawer)]',
    'motion-reduce:[transition:opacity_150ms_ease-out]',
]

const placements = {
    /*
     * Centred. `dialog-popup` (app.css) owns `top` and `scale` so a nested
     * dialog can push its parent back; nothing here may set either at rest.
     *
     * The popup is centred by `-translate-y-1/2`, so without a height bound a
     * tall form does not push the page down: it grows past both edges of the
     * viewport at once and its title and submit button end up off-screen
     * (measured on the firewall rule dialog: 1074px of popup in a 900px
     * window). A dialog that expects to be tall should still scroll its own
     * body, which keeps the header and footer pinned; this is the backstop.
     */
    center: [
        'dialog-popup left-1/2 max-h-[calc(100dvh-2rem)] -translate-x-1/2 -translate-y-1/2',
        'motion-safe:data-starting-style:[translate:calc(-50%_+_var(--dialog-from-x,0px))_calc(-50%_+_var(--dialog-from-y,0px))]',
        'motion-safe:data-ending-style:[translate:calc(-50%_+_var(--dialog-from-x,0px))_calc(-50%_+_var(--dialog-from-y,0px))]',
    ],
    // Anchored near the top, for the command bar: its list grows downwards
    // as results arrive instead of the whole popup re-centring.
    top: [
        'top-[12vh] left-1/2 max-h-[76dvh] -translate-x-1/2',
        'motion-safe:data-starting-style:[translate:calc(-50%_+_var(--dialog-from-x,0px))_var(--dialog-from-y,0px)]',
        'motion-safe:data-ending-style:[translate:calc(-50%_+_var(--dialog-from-x,0px))_var(--dialog-from-y,0px)]',
    ],
}

const surfaces = {
    // Dialogs are solid (handoff section 6): white, radius 18, the ring and
    // the 24/60 shadow, 20px in from every edge, 16px between rows. 520px is
    // the NewServerQuick dialog; wider forms pass their own `sm:max-w-*`.
    solid: 'bg-popover rounded-dialog shadow-dialog gap-4 p-5 sm:max-w-[520px]',
    // The command bar (Frost board): glass, radius 16, a 6px inset.
    glass: 'glass gap-0.5 rounded-2xl p-1.5 sm:max-w-[560px]',
}

interface DialogContentProps extends DialogPopupProps {
    /** `center` for dialogs; `top` keeps a growing list from re-centring. */
    placement?: keyof typeof placements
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

    // Before the height measurement below: it forces a layout, and the start
    // position has to be in place by the first one this effect can control.
    useGrowFromTrigger(popup)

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
            <DialogOverlay className={backdropClassName} />
            <DialogPrimitive.Popup
                ref={mergedRef}
                data-slot={'dialog-content'}
                style={stackStyle}
                className={cn(
                    // `grid-cols-[minmax(0,1fr)]` rather than the implicit
                    // `auto` column: a grid item's automatic minimum size is
                    // its min-content, so one unbreakable string (an SSH key,
                    // a token) sized the column past the max width and the
                    // header, fields and footer rendered wider than the popup.
                    'text-popover-foreground fixed z-50 grid w-full max-w-[calc(100%-2rem)] grid-cols-[minmax(0,1fr)] overflow-y-auto text-sm outline-none',
                    surfaces[surface],
                    placements[placement],
                    motion,
                    // A nested dialog has no backdrop of its own, so tint the
                    // measured and offset parent to make the stack legible.
                    'after:bg-foreground/5 after:pointer-events-none after:absolute after:inset-0 after:rounded-[inherit] after:opacity-0 after:transition-opacity after:duration-200 data-nested-dialog-open:after:opacity-100',
                    '[&:has([data-slot=dialog-footer]_[data-dialog-close])>[data-slot=dialog-corner-close]]:hidden',
                    className
                )}
                {...props}
            >
                <DialogStackContext.Provider value={reportDescendantHeight}>
                    {children}
                </DialogStackContext.Provider>
                {showCloseButton && (
                    <DialogPrimitive.Close
                        data-slot={'dialog-corner-close'}
                        className={
                            // Centred on the title's 24px line.
                            'text-faint hover:bg-hover hover:text-foreground focus-visible:shadow-focus rounded-control absolute top-4.5 right-4.5 flex size-7 items-center justify-center transition-colors outline-none disabled:pointer-events-none'
                        }
                    >
                        <IconX className={'size-4'} />
                        <span className={'sr-only'}>Close</span>
                    </DialogPrimitive.Close>
                )}
            </DialogPrimitive.Popup>
        </DialogPortal>
    )
}
DialogContent.displayName = 'DialogContent'

export default DialogContent
