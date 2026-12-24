import { cn } from '@/utils'
import { Dialog as SheetPrimitive } from '@base-ui/react/dialog'
import { Trans } from '@lingui/react/macro'
import { IconX } from '@tabler/icons-react'
import type { VariantProps } from 'class-variance-authority'

import {
    HoldWhileClosing,
    OverlayPresence,
} from '@/components/ui/Dialog/held-content.tsx'
import DiscardQuestion from '@/components/ui/ResponsiveDialog/DiscardQuestion.tsx'
import { SheetPortal } from '@/components/ui/Sheet'
import sheetVariants from '@/components/ui/Sheet/Sheet.variants.ts'
import SheetOverlay from '@/components/ui/Sheet/SheetOverlay.tsx'
import { OverSheetContext } from '@/components/ui/Sheet/over-sheet.ts'

export interface SheetContentProps
    extends
        Omit<SheetPrimitive.Popup.Props, 'className'>,
        VariantProps<typeof sheetVariants> {
    className?: string
}

const SheetContent = ({
    side = 'right',
    className,
    children,
    ...props
}: SheetContentProps) => (
    <SheetPortal>
        <SheetOverlay />
        <SheetPrimitive.Popup
            data-slot={'sheet-content'}
            className={cn(sheetVariants({ side }), className)}
            {...props}
        >
            <OverlayPresence />
            <OverSheetContext.Provider value={true}>
                <HoldWhileClosing>
                    {children}
                    <DiscardQuestion />
                </HoldWhileClosing>
            </OverSheetContext.Provider>
            <SheetPrimitive.Close
                data-slot={'sheet-corner-close'}
                className={
                    // Centered on the title's 24px line, as in a dialog.
                    'text-faint hover:bg-hover hover:text-foreground focus-visible:shadow-focus rounded-control absolute top-4.5 right-4.5 flex size-7 items-center justify-center transition-colors outline-none disabled:pointer-events-none'
                }
            >
                <IconX className={'size-4'} />
                <span className={'sr-only'}>
                    <Trans>Close</Trans>
                </span>
            </SheetPrimitive.Close>
        </SheetPrimitive.Popup>
    </SheetPortal>
)
SheetContent.displayName = 'SheetContent'

export default SheetContent
