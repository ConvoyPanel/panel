import { Dialog as SheetPrimitive } from '@base-ui/react/dialog'

import DialogRoot from '@/components/ui/Dialog/DialogRoot.tsx'

import SheetContent, { type SheetContentProps } from './SheetContent'
import SheetDescription from './SheetDescription'
import SheetFooter from './SheetFooter'
import SheetHeader from './SheetHeader'
import SheetOverlay from './SheetOverlay'
import SheetTitle from './SheetTitle'

const Sheet = DialogRoot
const SheetPortal = SheetPrimitive.Portal
const SheetTrigger = SheetPrimitive.Trigger
const SheetClose = SheetPrimitive.Close

export {
    Sheet,
    SheetPortal,
    SheetOverlay,
    SheetTrigger,
    SheetClose,
    SheetContent,
    type SheetContentProps,
    SheetHeader,
    SheetFooter,
    SheetTitle,
    SheetDescription,
}
