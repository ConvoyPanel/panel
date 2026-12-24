import { cn } from '@/utils'
import { Dialog as SheetPrimitive } from '@base-ui/react/dialog'

import { dialogBackdropClassName } from '@/components/ui/Dialog/DialogOverlay.tsx'

// The dialogs' scrim, on the sheet's timing.
const SheetOverlay = ({
    className,
    ...props
}: SheetPrimitive.Backdrop.Props) => (
    <SheetPrimitive.Backdrop
        data-slot={'sheet-overlay'}
        className={cn(
            dialogBackdropClassName,
            'ease-drawer data-ending-style:ease-drawer duration-[340ms] data-ending-style:duration-[220ms] motion-reduce:duration-150 motion-reduce:data-ending-style:duration-150',
            className
        )}
        {...props}
    />
)
SheetOverlay.displayName = 'SheetOverlay'

export default SheetOverlay
