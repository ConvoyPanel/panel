import { cn } from '@/utils'
import { Dialog as DialogPrimitive } from '@base-ui/react/dialog'

/**
 * The scrim behind a dialog or a sheet: a light gray wash, no blur (the
 * NewServerQuick board), so the page stays readable behind a short form. It
 * fades on the dialog's own timing and curve, out as well as in, so the page
 * never brightens under a dialog that is still there.
 */
export const dialogBackdropClassName = cn(
    'fixed inset-0 isolate z-50 bg-[rgb(24_26_32/0.32)] dark:bg-black/50',
    'transition-opacity duration-200 ease-out data-ending-style:duration-150 data-ending-style:ease-in',
    // Base UI attributes: data-starting-style/data-ending-style, NOT Radix's
    // data-[state=open]/[state=closed].
    'data-ending-style:opacity-0 data-starting-style:opacity-0'
)

const DialogOverlay = ({
    className,
    ...props
}: DialogPrimitive.Backdrop.Props) => (
    <DialogPrimitive.Backdrop
        data-slot={'dialog-overlay'}
        className={cn(dialogBackdropClassName, className)}
        {...props}
    />
)
DialogOverlay.displayName = 'DialogOverlay'

export default DialogOverlay
