import { Drawer as DrawerPrimitive } from '@base-ui/react/drawer'

import {
    DismissalProvider,
    useDismissalRoot,
} from '@/components/ui/Dialog/dismissal.ts'
import {
    RootOpenProvider,
    useCloseOnBack,
    useTrackedOpen,
} from '@/components/ui/Dialog/held-content.tsx'

const Drawer = (props: DrawerPrimitive.Root.Props) => {
    const { dismissal, ...root } = useDismissalRoot(props)
    const [open, track] = useTrackedOpen(props, root.onOpenChange)
    const actionsRef = useCloseOnBack(open, root.actionsRef)

    return (
        <RootOpenProvider value={open}>
            <DismissalProvider value={dismissal}>
                <DrawerPrimitive.Root
                    swipeDirection={'down'}
                    {...props}
                    actionsRef={actionsRef}
                    onOpenChange={track}
                    onOpenChangeComplete={root.onOpenChangeComplete}
                />
            </DismissalProvider>
        </RootOpenProvider>
    )
}
Drawer.displayName = 'Drawer'

export default Drawer
