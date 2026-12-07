import { Drawer as DrawerPrimitive } from '@base-ui/react/drawer'

import {
    RootOpenProvider,
    useTrackedOpen,
} from '@/components/ui/Dialog/held-content.tsx'

const Drawer = ({ onOpenChange, ...props }: DrawerPrimitive.Root.Props) => {
    const [open, track] = useTrackedOpen(props, onOpenChange)

    return (
        <RootOpenProvider value={open}>
            <DrawerPrimitive.Root
                swipeDirection={'down'}
                {...props}
                onOpenChange={track}
            />
        </RootOpenProvider>
    )
}
Drawer.displayName = 'Drawer'

export default Drawer
