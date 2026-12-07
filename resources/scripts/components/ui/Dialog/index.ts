import { Dialog as DialogPrimitive } from '@base-ui/react/dialog'
import { createElement } from 'react'

import DialogContent from './DialogContent'
import DialogDescription from './DialogDescription'
import DialogFooter from './DialogFooter'
import DialogHeader from './DialogHeader'
import DialogOverlay from './DialogOverlay'
import DialogRoot from './DialogRoot'
import DialogTitle from './DialogTitle'

const Dialog = DialogRoot
const DialogPortal = DialogPrimitive.Portal
const DialogTrigger = DialogPrimitive.Trigger

/**
 * Tagged so DialogContent can tell a footer that already has a way out
 * (Cancel, Close) and drop its corner close button.
 */
const DialogClose = (props: DialogPrimitive.Close.Props) =>
    createElement(DialogPrimitive.Close, {
        'data-dialog-close': '',
        ...props,
    } as DialogPrimitive.Close.Props)

export {
    Dialog,
    DialogPortal,
    DialogOverlay,
    DialogTrigger,
    DialogClose,
    DialogContent,
    DialogHeader,
    DialogFooter,
    DialogTitle,
    DialogDescription,
}
