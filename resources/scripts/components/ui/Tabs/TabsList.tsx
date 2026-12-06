import { cn } from '@/utils'
import { Tabs } from '@base-ui/react/tabs'
import { forwardRef } from 'react'

import TabsIndicator from './TabsIndicator'

const TabsList = forwardRef<HTMLDivElement, Tabs.List.Props>(
    // `activateOnFocus` is left at Base UI's default of `false`: arrow keys move
    // focus, and Enter/Space activates. It was forced to `true` here, which makes
    // merely arrowing onto a tab select it — fine for inert panels, but AuthDialog
    // fires a WebAuthn ceremony the moment its Passkey tab becomes active, so a
    // keyboard user could not read past the tab without a passkey prompt.
    ({ className, children, ...props }, ref) => (
        <Tabs.List
            ref={ref}
            className={cn(
                // The segmented track: segment grey, 2px around 30px tabs, so
                // the list is 34px like the buttons beside it (the same
                // control as SegmentedControl). `relative` anchors the slab.
                'rounded-control bg-segment text-muted-foreground relative inline-flex h-[34px] w-fit items-center justify-center p-0.5',
                className
            )}
            {...props}
        >
            {/* First in the DOM so the positioned triggers paint over it. */}
            <TabsIndicator />
            {children}
        </Tabs.List>
    )
)
TabsList.displayName = 'TabsList'

export default TabsList
