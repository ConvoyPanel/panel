import { Dialog as DialogPrimitive } from '@base-ui/react/dialog'

import { RootOpenProvider, useTrackedOpen } from './held-content'

/** Base UI's root, telling its content whether it is open (`HoldWhileClosing`). */
const DialogRoot = ({ onOpenChange, ...props }: DialogPrimitive.Root.Props) => {
    const [open, track] = useTrackedOpen(props, onOpenChange)

    return (
        <RootOpenProvider value={open}>
            <DialogPrimitive.Root {...props} onOpenChange={track} />
        </RootOpenProvider>
    )
}

export default DialogRoot
