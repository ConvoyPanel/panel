import { Dialog as DialogPrimitive } from '@base-ui/react/dialog'

import {
    RootOpenProvider,
    useCloseOnBack,
    useTrackedOpen,
} from './held-content'

/** Base UI's root, telling its content whether it is open (`HoldWhileClosing`). */
const DialogRoot = ({ onOpenChange, ...props }: DialogPrimitive.Root.Props) => {
    const [open, track] = useTrackedOpen(props, onOpenChange)
    const actionsRef = useCloseOnBack(open, props.actionsRef)

    return (
        <RootOpenProvider value={open}>
            <DialogPrimitive.Root
                {...props}
                actionsRef={actionsRef}
                onOpenChange={track}
            />
        </RootOpenProvider>
    )
}

export default DialogRoot
