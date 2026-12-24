import { Drawer as DrawerPrimitive } from '@base-ui/react/drawer'

import {
    RootOpenProvider,
    useCloseOnBack,
    useTrackedOpen,
} from '@/components/ui/Dialog/held-content.tsx'

const Drawer = ({ onOpenChange, ...props }: DrawerPrimitive.Root.Props) => {
    const [open, track] = useTrackedOpen(props, onOpenChange)
    const actionsRef = useCloseOnBack(open, props.actionsRef)

    return (
        <RootOpenProvider value={open}>
            <DrawerPrimitive.Root
                swipeDirection={'down'}
                {...props}
                actionsRef={actionsRef}
                onOpenChange={track}
            />
        </RootOpenProvider>
    )
}
Drawer.displayName = 'Drawer'

export default Drawer
