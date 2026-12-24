import { Dialog as DialogPrimitive } from '@base-ui/react/dialog'

import { DismissalProvider, useDismissalRoot } from './dismissal'
import {
    RootOpenProvider,
    useCloseOnBack,
    useTrackedOpen,
} from './held-content'

/**
 * Base UI's root, telling its content whether it is open (`HoldWhileClosing`)
 * and asking before it throws away what was typed (`dismissal.ts`).
 */
const DialogRoot = (props: DialogPrimitive.Root.Props) => {
    const { dismissal, ...root } = useDismissalRoot(props)
    const [open, track] = useTrackedOpen(props, root.onOpenChange)
    const actionsRef = useCloseOnBack(open, root.actionsRef)

    return (
        <RootOpenProvider value={open}>
            <DismissalProvider value={dismissal}>
                <DialogPrimitive.Root
                    {...props}
                    actionsRef={actionsRef}
                    onOpenChange={track}
                    onOpenChangeComplete={root.onOpenChangeComplete}
                />
            </DismissalProvider>
        </RootOpenProvider>
    )
}

export default DialogRoot
